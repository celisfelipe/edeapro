<?php

/**
 * Auditoria — Registro de quién hizo qué y cuándo
 * ================================================
 * Guarda en la tabla `auditoria` cada cambio que se hace en el sistema:
 *   - QUIÉN:  el usuario dueño del token (nombre, tipo y rol)
 *   - QUÉ:    la acción en palabras ("Eliminó un cliente") + los datos enviados
 *   - CUÁNDO: fecha y hora (zona horaria de Colombia, config/app.php)
 *   - DESDE:  la IP de donde vino la petición
 *
 * Cómo se usa:
 *   - VerificarToken llama a desdePeticion() DESPUÉS de que el controlador
 *     respondió. Así se registran automáticamente todas las rutas protegidas
 *     que aparecen en ACCIONES, sin tocar cada controlador.
 *   - AuthController llama a registrar() al iniciar sesión, y a
 *     registrarPorCorreo() en el registro y en los logins fallidos.
 *   - RecuperacionController llama a registrarPorCorreo() al pedir y al
 *     cambiar la contraseña olvidada (esas acciones no tienen sesión).
 *
 * Reglas:
 *   - Solo se registran las acciones de la lista ACCIONES (las consultas
 *     normales, como ver la lista de clientes, no se guardan).
 *   - Solo se registra si la acción salió bien (sin error HTTP y sin ok:false).
 *   - Las contraseñas y tokens NUNCA se guardan en el detalle.
 *   - Si algo falla al guardar la auditoría, la petición del usuario
 *     sigue normal: la auditoría nunca rompe el sistema.
 */

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class Auditoria
{
    /**
     * Acciones que se auditan: "MÉTODO ruta" => descripción para el admin.
     */
    const ACCIONES = [
        // Sesión y cliente
        'POST api/logout'                  => 'Cerró sesión',
        'POST api/citas/crear'             => 'Agendó una cita',
        'POST api/resenas/crear'           => 'Publicó una reseña',
        'POST api/cliente/actualizar'      => 'Actualizó sus datos',
        'POST api/cliente/mascotas/agregar'  => 'Agregó una mascota',
        'POST api/cliente/mascotas/eliminar' => 'Eliminó una mascota',
        'POST api/cliente/cancelar-cita'   => 'Canceló una cita',
        'POST api/cliente/reagendar-cita'  => 'Reagendó una cita',

        // Administrador
        'POST api/admin/citas/cancelar'       => 'Canceló una cita',
        'POST api/admin/clientes/editar'      => 'Editó un cliente',
        'POST api/admin/clientes/eliminar'    => 'Eliminó un cliente',
        'POST api/admin/empleados/agregar'    => 'Agregó un empleado',
        'POST api/admin/empleados/editar'     => 'Editó un empleado',
        'POST api/admin/empleados/eliminar'   => 'Eliminó un empleado',
        'POST api/admin/servicios/agregar'    => 'Agregó un servicio',
        'POST api/admin/servicios/editar'     => 'Editó un servicio',
        'POST api/admin/servicios/eliminar'   => 'Eliminó un servicio',
        'POST api/admin/adicionales/agregar'  => 'Agregó un adicional',
        'POST api/admin/adicionales/editar'   => 'Editó un adicional',
        'POST api/admin/adicionales/eliminar' => 'Eliminó un adicional',
        'POST api/admin/pagos/registrar'      => 'Registró un pago',
        'POST api/admin/horarios/disponibilidad'         => 'Cambió la disponibilidad de un estilista',
        'POST api/admin/disponibilidad-temporal/agregar'  => 'Agregó una disponibilidad temporal',
        'POST api/admin/disponibilidad-temporal/eliminar' => 'Eliminó una disponibilidad temporal',

        // Reportes descargados
        'GET api/reportes/citas/pdf'      => 'Descargó el reporte de citas (PDF)',
        'GET api/reportes/citas/excel'    => 'Descargó el reporte de citas (Excel)',
        'GET api/reportes/pagos/pdf'      => 'Descargó el reporte de pagos (PDF)',
        'GET api/reportes/pagos/excel'    => 'Descargó el reporte de pagos (Excel)',
        'GET api/reportes/clientes/pdf'   => 'Descargó el reporte de clientes (PDF)',
        'GET api/reportes/clientes/excel' => 'Descargó el reporte de clientes (Excel)',
        'GET api/empleado/reportes/citas/pdf'   => 'Descargó su reporte de citas (PDF)',
        'GET api/empleado/reportes/citas/excel' => 'Descargó su reporte de citas (Excel)',
    ];

    /**
     * ANTES de que el controlador haga el cambio, busca el nombre del
     * registro afectado (cliente, empleado, servicio, mascota, cita...).
     * Es necesario hacerlo antes: después de eliminar, ese registro ya no
     * existe y en la auditoría solo quedaría un número (id) sin sentido.
     * La llama VerificarToken antes de $next($request).
     */
    public static function antesDeLaAccion(Request $request): void
    {
        try {
            $clave = $request->method() . ' ' . $request->path();
            if (!isset(self::ACCIONES[$clave])) return;

            $registro = self::describirRegistro($clave, $request);
            if ($registro) {
                $request->attributes->set('auditoria_registro', $registro);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Texto legible del registro que la acción va a cambiar o borrar,
     * por ejemplo "Jose Lopez" o "Cita de Toby el 2026-12-01 a las 10:00".
     * Devuelve null si la acción no apunta a un registro existente.
     */
    private static function describirRegistro(string $clave, Request $request): ?string
    {
        $id = fn ($campo) => intval($request->input($campo));

        switch ($clave) {
            case 'POST api/admin/clientes/editar':
            case 'POST api/admin/clientes/eliminar':
                return DB::table('cliente')->where('id_cliente', $id('id_cliente'))
                    ->value(DB::raw("CONCAT_WS(' ', nombre, apellido)"));

            case 'POST api/admin/empleados/editar':
            case 'POST api/admin/empleados/eliminar':
            case 'POST api/admin/horarios/disponibilidad':
            case 'POST api/admin/disponibilidad-temporal/agregar':
                return DB::table('estilista')->where('id_estilista', $id('id_estilista'))
                    ->value(DB::raw("CONCAT_WS(' ', nombre_estilista, apellido_estilista)"));

            case 'POST api/admin/disponibilidad-temporal/eliminar':
                $d = DB::table('disponibilidad_estilista as d')
                    ->join('estilista as e', 'e.id_estilista', '=', 'd.id_estilista')
                    ->where('d.id_disponibilidad', $id('id_disponibilidad'))
                    ->select('e.nombre_estilista', 'e.apellido_estilista', 'd.fecha_inicio', 'd.fecha_fin')
                    ->first();
                return $d ? trim("{$d->nombre_estilista} {$d->apellido_estilista}") . " ({$d->fecha_inicio} a {$d->fecha_fin})" : null;

            case 'POST api/admin/servicios/editar':
                $s = DB::table('servicio')->where('id_servicio', $id('id_servicio'))->value('nombre_servicio');
                $r = DB::table('raza')->where('id_raza', $id('id_raza'))->value('nombre_raza');
                return ($s || $r) ? trim("{$s} · {$r}", ' ·') : null;

            case 'POST api/admin/servicios/eliminar':
                return DB::table('raza')->where('id_raza', $id('id_raza'))->value('nombre_raza');

            case 'POST api/admin/adicionales/editar':
            case 'POST api/admin/adicionales/eliminar':
                return DB::table('adicional')->where('id_adicional', $id('id_adicional'))->value('nombre_adicional');

            case 'POST api/cliente/mascotas/eliminar':
                return DB::table('mascota')->where('id_mascota', $id('id_mascota'))->value('nombre');

            case 'POST api/admin/citas/cancelar':
            case 'POST api/cliente/cancelar-cita':
            case 'POST api/cliente/reagendar-cita':
                // Para reagendar, esto guarda la fecha ANTERIOR; la nueva va en el detalle
                $c = DB::table('cita as c')
                    ->leftJoin('mascota as m', 'm.id_mascota', '=', 'c.id_mascota')
                    ->where('c.id_cita', $id('id_cita'))
                    ->select('m.nombre', 'c.fecha', 'c.hora')
                    ->first();
                return $c ? "Cita de {$c->nombre} el {$c->fecha} a las " . substr((string) $c->hora, 0, 5) : null;
        }

        return null;
    }

    /**
     * Revisa la petición que acaba de terminar y, si es una acción de la
     * lista y salió bien, la guarda en la auditoría.
     * La llama VerificarToken después de $next($request).
     */
    public static function desdePeticion(Request $request, $response): void
    {
        try {
            $accion = self::ACCIONES[$request->method() . ' ' . $request->path()] ?? null;
            if ($accion === null) return;

            // Solo acciones exitosas
            if ($response->getStatusCode() >= 400) return;
            if (str_contains((string) $response->headers->get('Content-Type'), 'json')) {
                $json = json_decode($response->getContent(), true);
                if (is_array($json) && ($json['ok'] ?? true) === false) return;
            }

            $roles = $request->attributes->get('auth_abilities', []);

            self::registrar(
                $request->attributes->get('auth_tokenable_type'),
                $request->attributes->get('auth_tokenable_id'),
                $roles[0] ?? '',
                $accion,
                $request
            );
        } catch (\Throwable $e) {
            report($e);   // queda en el log, pero el usuario no ve ningún error
        }
    }

    /**
     * Guarda un registro de auditoría.
     *
     * @param string  $tipo    'cliente' | 'estilista' (de personal_access_tokens),
     *                         o 'desconocido' si no se sabe quién fue
     * @param int     $id      id del cliente o del estilista (0 si es desconocido)
     * @param string  $rol     'cliente' | 'peluquero' | 'administrador' ('' si es desconocido)
     * @param string  $accion  descripción en palabras
     * @param Request $request la petición (para la ruta, la IP y los datos)
     */
    public static function registrar($tipo, $id, $rol, $accion, Request $request): void
    {
        try {
            // Se guarda el NOMBRE en ese momento: si después borran al
            // usuario, la auditoría sigue diciendo quién fue.
            $nombre = null;
            if ($tipo === 'cliente') {
                $nombre = DB::table('cliente')->where('id_cliente', $id)
                    ->value(DB::raw("CONCAT_WS(' ', nombre, apellido)"));
            } elseif ($tipo === 'estilista') {
                $nombre = DB::table('estilista')->where('id_estilista', $id)
                    ->value(DB::raw("CONCAT_WS(' ', nombre_estilista, apellido_estilista)"));
            }

            DB::table('auditoria')->insert([
                'tipo_usuario'   => $tipo,
                'id_usuario'     => $id,
                'nombre_usuario' => $nombre ?: 'Desconocido',
                'rol'            => $rol,
                'accion'         => $accion,
                'metodo'         => $request->method(),
                'ruta'           => '/' . $request->path(),
                'detalle'        => self::detalle($request),
                'ip'             => $request->ip(),
                'fecha'          => now(),
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Para acciones SIN sesión (registro, login fallido, recuperar contraseña):
     * busca la cuenta por correo. Si existe, el registro queda a nombre de
     * esa cuenta; si no, queda como "Desconocido" (el correo va en el detalle).
     */
    public static function registrarPorCorreo($correo, $accion, Request $request): void
    {
        try {
            $cliente = DB::table('cliente')->where('correo', $correo)->first();
            if ($cliente) {
                self::registrar('cliente', $cliente->id_cliente, 'cliente', $accion, $request);
                return;
            }

            $estilista = DB::table('estilista')->where('correo', $correo)->first();
            if ($estilista) {
                $rol = strtolower($estilista->rol) === 'administrador' ? 'administrador' : 'peluquero';
                self::registrar('estilista', $estilista->id_estilista, $rol, $accion, $request);
                return;
            }

            self::registrar('desconocido', 0, '', $accion, $request);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Datos que envió el usuario, en JSON, SIN contraseñas ni tokens.
     * Los archivos (como la foto del empleado) no se incluyen.
     */
    private static function detalle(Request $request): ?string
    {
        $datos = $request->input();

        foreach (array_keys($datos) as $campo) {
            if (preg_match('/contrasena|password|token|credential/i', $campo)) {
                unset($datos[$campo]);
            }
        }

        // Nombre del registro afectado (lo buscó antesDeLaAccion), de primero
        $registro = $request->attributes->get('auditoria_registro');
        if ($registro) {
            $datos = ['registro' => $registro] + $datos;
        }

        if (empty($datos)) return null;

        return mb_substr(json_encode($datos, JSON_UNESCAPED_UNICODE), 0, 2000);
    }
}