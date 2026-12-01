<?php

/**
 * AuditoriaAdminController
 * ========================
 * Muestra al administrador el historial de auditoría (auditoria.js):
 * quién hizo cada cambio, qué hizo, cuándo y desde qué IP.
 *
 * Los registros los guarda app/Services/Auditoria.php automáticamente
 * (desde VerificarToken y al iniciar sesión). Aquí solo se consultan:
 * la auditoría no se puede editar ni borrar desde el sistema.
 *
 * Ruta: GET /api/admin/auditoria?mes=YYYY-MM&grupo=personal|clientes&pagina=1&por_pagina=20|10&buscar=texto
 *
 * Se separa en dos pestañas porque los clientes generan muchos más
 * registros que el personal y no deben tapar los cambios del admin.
 */

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AuditoriaAdminController extends Controller
{
    /** Registros por página: 20 en computador, 10 en celular (lo pide auditoria.js) */
    const POR_PAGINA         = 20;
    const POR_PAGINA_CELULAR = 10;

    /**
     * Registros del mes pedido (por defecto, el mes actual), de la
     * pestaña elegida, del más reciente al más antiguo, de 20 en 20
     * (de 10 en 10 en el celular).
     */
    public function index(Request $request)
    {
        $mes = (string) $request->query('mes');
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $mes)) {
            $mes = now()->format('Y-m');
        }

        $desde = Carbon::createFromFormat('Y-m-d H:i:s', $mes . '-01 00:00:00');
        $hasta = $desde->copy()->addMonth();

        // Pestaña: 'personal' (admin y peluqueros) o 'clientes'.
        // Los intentos con correos no registrados ('desconocido') van con
        // clientes, porque vienen del login y la recuperación públicos.
        $grupo = $request->query('grupo') === 'clientes' ? 'clientes' : 'personal';
        $tiposClientes = ['cliente', 'desconocido'];

        $delMes = DB::table('auditoria')
            ->where('fecha', '>=', $desde)
            ->where('fecha', '<', $hasta);

        // Cuántos registros hay en cada pestaña (el número de la pestaña)
        $conteoClientes = (clone $delMes)->whereIn('tipo_usuario', $tiposClientes)->count();
        $conteoPersonal = (clone $delMes)->where('tipo_usuario', 'estilista')->count();

        $consulta = clone $delMes;
        if ($grupo === 'clientes') {
            $consulta->whereIn('tipo_usuario', $tiposClientes);
        } else {
            $consulta->where('tipo_usuario', 'estilista');
        }

        // Buscador: busca en todo el mes de la pestaña, no solo en la página actual
        $texto = trim((string) $request->query('buscar', ''));
        if ($texto !== '') {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $texto) . '%';
            $consulta->where(function ($q) use ($like) {
                $q->where('nombre_usuario', 'like', $like)
                  ->orWhere('rol', 'like', $like)
                  ->orWhere('accion', 'like', $like)
                  ->orWhere('detalle', 'like', $like)
                  ->orWhere('ip', 'like', $like);
            });
        }

        // Paginación: 20 por página (10 en celular) para que la lista no se
        // vuelva eterna. Solo se aceptan esos dos valores.
        $porPagina = intval($request->query('por_pagina')) === self::POR_PAGINA_CELULAR
            ? self::POR_PAGINA_CELULAR
            : self::POR_PAGINA;

        $total   = (clone $consulta)->count();
        $paginas = max(1, (int) ceil($total / $porPagina));
        $pagina  = min(max(1, intval($request->query('pagina', 1))), $paginas);

        $registros = $consulta
            ->orderByDesc('id_auditoria')
            ->offset(($pagina - 1) * $porPagina)
            ->limit($porPagina)
            ->get();

        return response()->json([
            'ok'         => true,
            'mes'        => $mes,
            'grupo'      => $grupo,
            'conteos'    => ['personal' => $conteoPersonal, 'clientes' => $conteoClientes],
            'registros'  => $registros,
            'total'      => $total,
            'pagina'     => $pagina,
            'paginas'    => $paginas,
            'por_pagina' => $porPagina,
        ]);
    }
}