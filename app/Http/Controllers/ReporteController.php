<?php

/**
 * ReporteController
 * =================
 * Genera los reportes del negocio en PDF y Excel.
 *
 * Todos los reportes llevan: datos del negocio, período, quién y cuándo
 * los generó, un resumen con los números clave y la tabla con su total.
 * Los PDF usan las vistas de resources/views/reportes/ (plantilla común);
 * los Excel usan App\Exports\ReporteExport.
 *
 * Período: parámetro ?mes=AAAA-MM (ej. 2026-11). Si no llega o es inválido,
 * se usa el mes actual. Aplica a citas y pagos; el de clientes es la lista
 * completa, con las citas que cada cliente tuvo en ese mes.
 *
 * Rutas:
 *   GET /api/reportes/citas/pdf      → PDF de citas
 *   GET /api/reportes/pagos/pdf      → PDF de pagos
 *   GET /api/reportes/clientes/pdf   → PDF de clientes
 *   GET /api/reportes/citas/excel    → Excel de citas
 *   GET /api/reportes/pagos/excel    → Excel de pagos
 *   GET /api/reportes/clientes/excel → Excel de clientes
 */

namespace App\Http\Controllers;

use App\Exports\ReporteExport;
use App\Services\Disponibilidad;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;

class ReporteController extends Controller
{
    private const MESES = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio',
                           'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];

    // ══ CITAS ════════════════════════════════════════════════════

    /** PDF de todas las citas del mes */
    public function citasPdf(Request $request)
    {
        return $this->pdf('reportes.citas', $this->datosCitas($request), 'reporte-citas');
    }

    /** Excel de todas las citas del mes */
    public function citasExcel(Request $request)
    {
        return $this->excelCitas($this->datosCitas($request), 'reporte-citas');
    }

    /** PDF de las citas del mes del estilista autenticado (panel empleado) */
    public function misCitasPdf(Request $request)
    {
        $id = intval($request->attributes->get('auth_tokenable_id'));
        return $this->pdf('reportes.citas', $this->datosCitas($request, $id), 'mis-citas');
    }

    /** Excel de las citas del mes del estilista autenticado (panel empleado) */
    public function misCitasExcel(Request $request)
    {
        $citas = DB::select("SELECT * FROM citas_completas ORDER BY fecha DESC, hora ASC");

        $pdf = Pdf::loadView('reportes.citas', [
            'citas' => $citas,
            'fecha' => now()->format('d/m/Y H:i')
        ]);

        return $pdf->download('reporte-citas.pdf');
    }

    // ══ PAGOS ════════════════════════════════════════════════════

    /** PDF de los pagos del mes */
    public function pagosPdf(Request $request)
    {
        return $this->pdf('reportes.pagos', $this->datosPagos($request), 'reporte-pagos');
    }

    /** Excel de los pagos del mes */
    public function pagosExcel(Request $request)
    {
        $d = $this->datosPagos($request);

        $filas = array_map(fn($p) => [
            str_pad($p->id_pago, 4, '0', STR_PAD_LEFT),
            $this->fecha($p->fecha_pago),
            "{$p->nombre_cliente} {$p->apellido_cliente}",
            $p->mascota . ($p->nombre_raza ? " · {$p->nombre_raza}" : ''),
            $p->detalle,
            $p->metodo_pago,
            $p->monto !== null ? (float) $p->monto : null,   // número real, para poder sumar en Excel
        ], $d['pagos']);

        $total = ['TOTAL (' . count($d['pagos']) . ' pagos)', '', '', '', '', '', (float) $d['total']];

        return $this->excel($d, ['N.º', 'Fecha', 'Cliente', 'Mascota', 'Servicio', 'Método', 'Monto'],
                            $filas, [6], $total, 'reporte-pagos');
    }

    /**
     * Pagos del mes con el detalle de lo cobrado (servicio + adicionales),
     * el total y lo recaudado por cada método de pago.
     */
    private function datosPagos(Request $request): array
    {
        $periodo = $this->periodo($request);

        $pagos = DB::select("
            SELECT p.id_pago, p.fecha_pago, p.metodo_pago, p.monto,
                   cl.nombre AS nombre_cliente, cl.apellido AS apellido_cliente,
                   m.nombre AS mascota, r.nombre_raza,
                   s.nombre_servicio,
                   (SELECT GROUP_CONCAT(a.nombre_adicional ORDER BY a.nombre_adicional SEPARATOR ', ')
                    FROM adicional_cita ac JOIN adicional a ON a.id_adicional = ac.id_adicional
                    WHERE ac.id_cita = ci.id_cita) AS adicionales
            FROM pago p
            JOIN cita ci    ON p.id_cita       = ci.id_cita
            JOIN cliente cl ON ci.id_cliente   = cl.id_cliente
            JOIN mascota m  ON ci.id_mascota   = m.id_mascota
            JOIN servicio s ON ci.id_servicio  = s.id_servicio
            LEFT JOIN raza r ON ci.id_raza     = r.id_raza
            WHERE p.fecha_pago BETWEEN ? AND ?
            ORDER BY p.fecha_pago, p.id_pago
        ", [$periodo['desde'], $periodo['hasta']]);

        // Qué se cobró: "Pelo corto + Desenredado", o solo los adicionales
        // si es una cita de solo adicionales ("Corte de uñas")
        $total = 0;
        $porMetodo = [];
        foreach ($pagos as $p) {
            $p->detalle = $p->nombre_servicio === Disponibilidad::SERVICIO_INDIVIDUAL
                ? ($p->adicionales ?: $p->nombre_servicio)
                : $p->nombre_servicio . ($p->adicionales ? " + {$p->adicionales}" : '');

            $total += (float) $p->monto;
            $porMetodo[$p->metodo_pago]['cantidad'] = ($porMetodo[$p->metodo_pago]['cantidad'] ?? 0) + 1;
            $porMetodo[$p->metodo_pago]['total']    = ($porMetodo[$p->metodo_pago]['total'] ?? 0) + (float) $p->monto;
        }

        return $this->comunes($request, 'Reporte de pagos', $periodo)
             + ['pagos' => $pagos, 'total' => $total, 'porMetodo' => $porMetodo];
    }

    // ══ CLIENTES ═════════════════════════════════════════════════

    /** PDF de clientes */
    public function clientesPdf(Request $request)
    {
        return $this->pdf('reportes.clientes', $this->datosClientes($request), 'reporte-clientes');
    }

    /** Excel de clientes */
    public function clientesExcel(Request $request)
    {
        $d = $this->datosClientes($request);

        $filas = array_map(fn($c) => [
            "{$c->nombre} {$c->apellido}",
            $c->telefono,
            $c->correo,
            (int) $c->mascotas,
            (int) $c->citas_mes,
            (int) $c->total_citas,
            $c->ultima_cita ? $this->fecha($c->ultima_cita) : '—',
        ], $d['clientes']);

        $r = $d['resumen'];
        $total = ["Total: {$r['total']} clientes", '', '', '', $r['activos_mes'] . ' con citas en el mes', '', ''];

        return $this->excel($d, ['Cliente', 'Teléfono', 'Correo', 'Mascotas', 'Citas del mes', 'Citas en total', 'Última cita'],
                            $filas, [], $total, 'reporte-clientes');
    }

    /**
     * Todos los clientes con sus mascotas activas, las citas que tuvieron en
     * el mes elegido, el total histórico y la fecha de su última cita.
     */
    private function datosClientes(Request $request): array
    {
        $periodo = $this->periodo($request);

        $clientes = DB::select("
        SELECT c.id_cliente, c.nombre, c.apellido, c.telefono, c.correo,
            COUNT(ci.id_cita) AS total_citas
        FROM cliente c
        LEFT JOIN cita ci ON c.id_cliente = ci.id_cliente
        GROUP BY c.id_cliente, c.nombre, c.apellido, c.telefono, c.correo
        ORDER BY c.apellido ASC
");

        $pdf = Pdf::loadView('reportes.clientes', [
            'clientes' => $clientes,
            'fecha'    => now()->format('d/m/Y H:i')
        ]);

        return $pdf->download('reporte-clientes.pdf');
    }

}
