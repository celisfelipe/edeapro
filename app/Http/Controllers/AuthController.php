<?php

/**
 * AuthController
 * ==============
 * Maneja el inicio de sesión y el registro de clientes.
 *
 * Ruta login:    POST /api/login
 * Ruta registro: POST /api/registro
 * Ruta Google:   POST /api/login/google
 * SEGURIDAD IMPLEMENTADA:
 * - Validación de datos de entrada
 * - Sanitización de datos
 * - Contraseñas hasheadas con bcrypt
 * - Tokens de autenticación
 * - Rate limiting en rutas
 */

namespace App\Http\Controllers;

use App\Services\Auditoria;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Http;

class AuthController extends Controller
{
    /**
     * Login — verifica correo y contraseña hasheada.
     * Genera un token y lo guarda en personal_access_tokens.
     */
    public function login(Request $request)
    {
        // Validar que los campos no vengan vacíos y con formato correcto
        $request->validate([
        'correo'     => 'required|email',
        'contrasena' => ['required', 'min:8', 'regex:/^(?=.*[A-Z])(?=.*\d).{8,}$/']
        ]);

        // Sanitizar datos de entrada
        $correo     = filter_var(trim($request->input('correo')), FILTER_SANITIZE_EMAIL);
        $contrasena = $request->input('contrasena');

        // Buscar cliente por correo
        $cliente = DB::table('cliente')
            ->where('correo', $correo)
            ->first();

        // Verificar contraseña con bcrypt
        if ($cliente && Hash::check($contrasena, $cliente->contrasena)) {
            return $this->respuestaCliente($cliente);
        }

        // Buscar estilista por correo
        $estilista = DB::table('estilista')
            ->where('correo', $correo)
            ->first();

        // Verificar contraseña con bcrypt
        if ($estilista && Hash::check($contrasena, $estilista->contrasena)) {
            // Un estilista desactivado por el admin ya no puede entrar
            if ($estilista->estado === 'Inactivo') {
                Auditoria::registrarPorCorreo($correo, 'Intentó iniciar sesión con una cuenta inactiva', $request);
                return response()->json([
                    'ok'    => false,
                    'error' => 'Tu cuenta está inactiva. Comunícate con el administrador.'
                ]);
            }

            $rol   = strtolower($estilista->rol) === 'administrador' ? 'administrador' : 'peluquero';
            $token = $this->generarToken('estilista', $estilista->id_estilista, $rol);
            return response()->json([
                'ok'    => true,
                'rol'   => $rol,
                'user'  => [
                    'id_estilista'       => $estilista->id_estilista,
                    'nombre_estilista'   => $estilista->nombre_estilista,
                    'apellido_estilista' => $estilista->apellido_estilista,
                    'correo'             => $estilista->correo,
                    'rol'                => $rol
                ],
                'token' => $token
            ]);
        }

        // Auditoría: intento fallido (se guarda el correo, NUNCA la contraseña)
        Auditoria::registrarPorCorreo($correo, 'Intento de inicio de sesión fallido', $request);

        return response()->json([
            'ok'    => false,
            'error' => 'Correo o contraseña incorrectos'
        ]);
    }

    /**
     * Logout — revoca el token con el que se hizo la petición.
     * Ruta: POST /api/logout (detrás de verificar.token, así que el token ya es válido).
     * Sin esto el token seguía sirviendo hasta expirar aunque el usuario cerrara sesión.
     */
    public function logout(Request $request)
    {
        $plainToken = substr($request->header('Authorization'), 7);

        DB::table('personal_access_tokens')
            ->where('token', hash('sha256', $plainToken))
            ->delete();

        return response()->json(['ok' => true]);
    }

        /**
     * Login con Google — solo para clientes.
     * Ruta: POST /api/login/google
     *
     * El navegador manda la "credencial" que entregó el botón de Google.
     * Antes de confiar en ella, Laravel le pregunta a Google si es auténtica,
     * para que nadie pueda inventarse un correo ajeno.
     * Si el correo todavía no es cliente, se crea la cuenta.
     */
    public function loginGoogle(Request $request)
    {
        $request->validate(['credential' => 'required|string']);

        // 1. Google revisa que la credencial sea suya y que no esté vencida
        $respuesta = Http::get('https://oauth2.googleapis.com/tokeninfo', [
            'id_token' => $request->input('credential')
        ]);

        $google = $respuesta->json();

        // 2. Debe ser para NUESTRA app (aud = nuestro ID) y con correo verificado
        if ($respuesta->failed()
            || ($google['aud'] ?? '') !== config('services.google.client_id')
            || ($google['email_verified'] ?? '') !== 'true') {
            return response()->json([
                'ok'    => false,
                'error' => 'No se pudo verificar tu cuenta de Google.'
            ]);
        }

        $correo  = $google['email'];
        $cliente = DB::table('cliente')->where('correo', $correo)->first();

        if (!$cliente) {
            // 3. Los empleados entran con correo y contraseña, no con Google
            if (DB::table('estilista')->where('correo', $correo)->exists()) {
                return response()->json([
                    'ok'    => false,
                    'error' => 'Esta cuenta es de un empleado. Inicia sesión con tu correo y contraseña.'
                ]);
            }

            // 4. Primera vez: se crea el cliente con los datos de Google.
            //    La tabla exige contraseña, así que se guarda una al azar que
            //    nadie conoce. Si luego quiere una, usa "Recuperar contraseña".
            $id_cliente = DB::table('cliente')->insertGetId([
                'nombre'     => mb_substr(strip_tags($google['given_name'] ?? 'Cliente'), 0, 100),
                'apellido'   => mb_substr(strip_tags($google['family_name'] ?? ''), 0, 100),
                'correo'     => $correo,
                'telefono'   => null,
                'direccion'  => '',
                'contrasena' => Hash::make(Str::random(40))
            ]);

            $cliente = DB::table('cliente')->where('id_cliente', $id_cliente)->first();

            Auditoria::registrar('cliente', $id_cliente, 'cliente', 'Se registró con Google', $request);
        }

        return $this->respuestaCliente($cliente);
    }

    /**
     * Respuesta de "sesión iniciada" para un cliente.
     * La usan el login normal y el de Google, así los dos devuelven lo mismo.
     */
    private function respuestaCliente($cliente)
    {
        $token = $this->generarToken('cliente', $cliente->id_cliente, 'cliente');

        return response()->json([
            'ok'    => true,
            'rol'   => 'cliente',
            'user'  => [
                'id_cliente' => $cliente->id_cliente,
                'nombre'     => $cliente->nombre,
                'apellido'   => $cliente->apellido,
                'correo'     => $cliente->correo,
                'rol'        => 'cliente'
            ],
            'token' => $token
        ]);
    }

    /**
     * Genera un token único y lo guarda en personal_access_tokens.
     * Elimina tokens anteriores del mismo usuario antes de crear uno nuevo.
     */
    private function generarToken($tipo, $id, $rol)
    {
        $plainToken = Str::random(40);

        // Eliminar tokens anteriores del mismo usuario
        DB::table('personal_access_tokens')
            ->where('tokenable_type', $tipo)
            ->where('tokenable_id', $id)
            ->delete();

        // Guardar token hasheado en la BD
        DB::table('personal_access_tokens')->insert([
            'tokenable_type' => $tipo,
            'tokenable_id'   => $id,
            'name'           => 'auth_token',
            'token'          => hash('sha256', $plainToken),
            'abilities'      => json_encode([$rol]),
            'expires_at'     => now()->addDays(1),
            'created_at'     => now(),
            'updated_at'     => now()
        ]);

        // Auditoría: queda registrado quién inició sesión y cuándo
        Auditoria::registrar($tipo, $id, $rol, 'Inició sesión', request());

        return $plainToken;
    }

    /**
     * Registro — crea un nuevo cliente con sus mascotas.
     * Sanitiza y hashea la contraseña antes de guardar.
     */
    public function registro(Request $request)
    {
        // Validar datos del registro
        $request->validate([
    'nombre'     => ['required', 'string', 'max:100', 'regex:/^[a-zA-ZáéíóúÁÉÍÓÚñÑ\s]{2,}$/'],
    'apellido'   => ['required', 'string', 'max:100', 'regex:/^[a-zA-ZáéíóúÁÉÍÓÚñÑ\s]{2,}$/'],
    'correo'     => 'required|email|max:150',
    'telefono'   => ['required', 'regex:/^\d{10}$/'],
    'contrasena' => ['required', 'min:8', 'regex:/^(?=.*[A-Z])(?=.*\d).{8,}$/']
    ]);

        // Sanitizar — limpiar espacios extra y caracteres peligrosos
        $nombre     = strip_tags(trim($request->input('nombre')));
        $apellido   = strip_tags(trim($request->input('apellido')));
        $telefono   = strip_tags(trim($request->input('telefono')));
        $correo     = filter_var(trim($request->input('correo')), FILTER_SANITIZE_EMAIL);
        $direccion  = strip_tags(trim($request->input('direccion', '')));
        $contrasena = $request->input('contrasena');
        $mascotas   = json_decode($request->input('mascotas'), true);

        // Verificar si el correo ya existe
        $existe = DB::table('cliente')->where('correo', $correo)->first();
        if ($existe) {
            return response()->json(['ok' => false, 'error' => 'El correo ya está registrado']);
        }

        // Insertar cliente con contraseña hasheada
        $id_cliente = DB::table('cliente')->insertGetId([
            'nombre'     => $nombre,
            'apellido'   => $apellido,
            'telefono'   => $telefono,
            'correo'     => $correo,
            'direccion'  => $direccion,
            'contrasena' => Hash::make($contrasena)
        ]);

        // Insertar mascotas asociadas al cliente
        if ($mascotas && count($mascotas) > 0) {
            foreach ($mascotas as $mascota) {
                DB::table('mascota')->insert([
                    'id_cliente' => $id_cliente,
                    'nombre'     => strip_tags(trim($mascota['nombre'])),
                    'edad'       => intval($mascota['edad']),
                    'genero'     => strip_tags(trim($mascota['genero'])),
                    'especie'    => strip_tags(trim($mascota['tipo']))
                ]);
            }
        }

        // Auditoría: cuenta nueva (el detalle no incluye la contraseña)
        Auditoria::registrar('cliente', $id_cliente, 'cliente', 'Se registró', $request);

        return response()->json(['ok' => true, 'mensaje' => 'Registro exitoso']);
    }
}