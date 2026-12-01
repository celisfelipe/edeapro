/**
 * auditoria.js — Panel Administrador / Auditoría
 * ===============================================
 * Muestra el historial de auditoría: quién hizo cada cambio, qué hizo,
 * cuándo y desde qué IP. Solo lectura (los registros no se editan).
 * Solo accesible con sesión de administrador (ver sesion.js).
 *
 * Conecta con la API de Laravel:
 *   GET /api/admin/auditoria?mes=YYYY-MM&grupo=personal|clientes&pagina=N&buscar=texto
 *       → 20 registros de esa página + total, número de páginas y
 *         cuántos registros tiene cada pestaña en el mes
 *
 * Dos pestañas: "Personal" (admin y peluqueros) y "Clientes", porque los
 * clientes generan muchos más registros y taparían los cambios del personal.
 * La tabla va de 20 en 20 (paginación) para que no se vuelva eterna.
 * En el celular va de 10 en 10 y cada registro es una tarjeta corta.
 *
 * Depende de: fetchToken.js (fetchAuth), sesion.js (verificarSesionAdmin),
 *             formatoHora.js (formatoHora12), utils.js (escaparHTML).
 */

// Pestaña elegida: 'personal' o 'clientes'
let grupoAuditoria = 'personal';

// Página actual de la tabla (empieza en 1)
let paginaAuditoria = 1;

// Temporizador del buscador: espera a que el admin deje de escribir
let esperaBuscador = null;

// Registros de la página que se está viendo (para abrir su detalle)
let registrosPagina = [];

document.addEventListener('DOMContentLoaded', function () {
    if (!verificarSesionAdmin()) return;

    // Por defecto, el mes actual
    const inputMes = document.getElementById('auditoria-mes');
    const hoy = new Date();
    inputMes.value = `${hoy.getFullYear()}-${String(hoy.getMonth() + 1).padStart(2, '0')}`;
    inputMes.addEventListener('change', () => irPaginaAuditoria(1));

    // El buscador consulta al servidor 400 ms después de la última tecla
    document.getElementById('buscador').addEventListener('input', () => {
        clearTimeout(esperaBuscador);
        esperaBuscador = setTimeout(() => irPaginaAuditoria(1), 400);
    });

    document.querySelectorAll('.tab-auditoria').forEach(tab => {
        tab.addEventListener('click', () => cambiarGrupoAuditoria(tab.dataset.grupo));
    });

    // Clic en una fila → panel lateral con el detalle completo
    document.getElementById('tabla-auditoria').addEventListener('click', e => {
        const fila = e.target.closest('tr[data-indice]');
        if (fila) abrirDetalleAuditoria(registrosPagina[Number(fila.dataset.indice)]);
    });

    // Cerrar el panel: con la X, haciendo clic afuera o con Escape
    document.getElementById('auditoria-detalle-close').addEventListener('click', cerrarDetalleAuditoria);
    document.getElementById('auditoria-detalle-overlay').addEventListener('click', function (e) {
        if (e.target === this) cerrarDetalleAuditoria();
    });
    document.addEventListener('keydown', e => {
        if (e.key === 'Escape') cerrarDetalleAuditoria();
    });

    cargarAuditoria();
});

/**
 * Cambia de pestaña (Personal / Clientes) y vuelve a la página 1.
 *
 * @param {string} grupo - 'personal' | 'clientes'
 * @returns {void}
 */
function cambiarGrupoAuditoria(grupo) {
    if (grupo === grupoAuditoria) return;
    grupoAuditoria = grupo;

    document.querySelectorAll('.tab-auditoria').forEach(tab => {
        const activa = tab.dataset.grupo === grupo;
        tab.classList.toggle('activa', activa);
        tab.setAttribute('aria-selected', activa ? 'true' : 'false');
    });

    irPaginaAuditoria(1);
}

/**
 * Va a una página de la tabla y la carga del servidor.
 *
 * @param {number} pagina - número de página (empieza en 1)
 * @returns {void}
 */
function irPaginaAuditoria(pagina) {
    paginaAuditoria = pagina;
    cargarAuditoria();
}

/**
 * Trae del servidor la página actual con el mes, la pestaña y el texto
 * del buscador, y la muestra.
 *
 * @returns {void}
 */
function cargarAuditoria() {
    const tabla  = document.getElementById('tabla-auditoria');
    const params = new URLSearchParams({
        mes:    document.getElementById('auditoria-mes').value,
        grupo:  grupoAuditoria,
        pagina: paginaAuditoria,
        // En el celular, 10 por página para no hacer tanto scroll
        por_pagina: window.matchMedia('(max-width: 640px)').matches ? 10 : 20,
        buscar: document.getElementById('buscador').value.trim(),
    });

    tabla.innerHTML = '<tr><td colspan="7">Cargando auditoría...</td></tr>';

    fetchAuth(`${API_BASE}/api/admin/auditoria?${params}`)
    .then(res => res.json())
    .then(data => {
        if (!data.ok) throw new Error();

        document.getElementById('conteo-personal').textContent = data.conteos.personal;
        document.getElementById('conteo-clientes').textContent = data.conteos.clientes;

        paginaAuditoria = data.pagina;
        mostrarAuditoria(data.registros);
        mostrarPaginacionAuditoria(data);
    })
    .catch(() => {
        tabla.innerHTML = '<tr><td colspan="7">No se pudo cargar la auditoría</td></tr>';
        document.getElementById('auditoriaFooter').innerHTML = '';
    });
}

/**
 * Pinta las filas de la tabla. Cada celda lleva una clase (aud-accion,
 * aud-fecha...) para que en el celular se acomode como tarjeta corta.
 *
 * @param {Array} registros - registros de auditoría a mostrar
 * @returns {void}
 */
function mostrarAuditoria(registros) {
    const tabla = document.getElementById('tabla-auditoria');

    registrosPagina = registros;

    if (registros.length === 0) {
        tabla.innerHTML = '<tr><td colspan="7">No hay registros para mostrar</td></tr>';
        return;
    }

    tabla.innerHTML = registros.map((r, i) => `
            <tr class="fila-auditoria" data-indice="${i}" title="Ver detalle">
                <td class="aud-fecha">${escaparHTML(formatoFechaAuditoria(r.fecha))}</td>
                <td class="aud-usuario">${escaparHTML(r.nombre_usuario)}</td>
                <td class="aud-rol">${etiquetaRol(r.rol)}</td>
                <td class="aud-accion">${escaparHTML(r.accion)}</td>
                <td class="aud-registro">${escaparHTML(resumenRegistro(r))}</td>
                <td class="aud-ip">${escaparHTML(r.ip || '')}</td>
                <td class="aud-ver"><i class="fa-solid fa-chevron-right" aria-hidden="true"></i></td>
            </tr>`).join('');
}

/**
 * Resumen corto para la tabla: A QUÉ registro afectó la acción.
 * Ej: "blessd el bendito", "Cita de Toby el 2026-12-01 a las 10:00".
 * Si no hay registro (inicio de sesión, por ejemplo), muestra el correo.
 *
 * @param {Object} r - registro de auditoría
 * @returns {string}
 */
function resumenRegistro(r) {
    const datos = leerDetalle(r.detalle);
    if (datos.registro) return datos.registro;
    if (datos.cobros) {
        const cobros = listaCobros(datos.cobros);
        const total  = cobros.reduce((suma, c) => suma + Number(c.monto || 0), 0);
        return `${cobros.length} ${cobros.length === 1 ? 'cobro' : 'cobros'} · ${pesos(total)}`;
    }
    if (datos.correo)   return datos.correo;
    if (datos.mes)      return `Mes ${datos.mes}`;
    return '—';
}

/**
 * Abre el panel lateral con todo el detalle de un registro:
 * quién, qué, cuándo, el registro afectado, los datos enviados con
 * nombres claros, y aparte (en gris) los datos técnicos: IDs, IP y ruta.
 *
 * @param {Object} r - registro de auditoría
 * @returns {void}
 */
function abrirDetalleAuditoria(r) {
    if (!r) return;

    const datos = leerDetalle(r.detalle);
    const fila = (icono, etiqueta, valorHTML) => `
        <div class="detalle-row">
            <span class="detalle-label"><i class="fa-solid ${icono}"></i> ${etiqueta}</span>
            <span class="detalle-value">${valorHTML}</span>
        </div>`;

    let html = '';
    html += fila('fa-bolt', 'Acción', escaparHTML(r.accion));
    html += fila('fa-user', 'Usuario', `${escaparHTML(r.nombre_usuario)} ${etiquetaRol(r.rol)}`);
    html += fila('fa-clock', 'Fecha y hora', escaparHTML(formatoFechaAuditoria(r.fecha)));
    if (datos.registro) {
        html += fila('fa-bullseye', 'Registro afectado', escaparHTML(datos.registro));
    }

    // Datos que se enviaron, con nombres claros (sin los IDs técnicos)
    const campos = Object.entries(datos)
        .filter(([campo]) => campo !== 'registro' && !campo.startsWith('id_'));
    if (campos.length > 0) {
        html += `<div class="aud-seccion">Datos enviados</div>`;
        campos.forEach(([campo, valor]) => {
            html += fila('fa-angle-right', escaparHTML(nombreCampo(campo)), escaparHTML(valorLegible(valor)));
        });
    }

    // Datos técnicos: IDs, IP y la ruta de la API (en gris y pequeño)
    const ids = Object.entries(datos).filter(([campo]) => campo.startsWith('id_'));
    html += `<div class="aud-seccion">Datos técnicos</div><div class="aud-tecnico">`;
    ids.forEach(([campo, valor]) => {
        html += `<div><span>${escaparHTML(nombreCampo(campo))}</span> ${escaparHTML(valorLegible(valor))}</div>`;
    });
    html += `<div><span>IP</span> ${escaparHTML(r.ip || '—')}</div>`;
    html += `<div><span>Ruta</span> ${escaparHTML(r.metodo)} ${escaparHTML(r.ruta)}</div>`;
    html += `</div>`;

    document.getElementById('auditoria-detalle-body').innerHTML = html;
    document.getElementById('auditoria-detalle-overlay').classList.add('open');
}

/** Cierra el panel lateral de detalle. */
function cerrarDetalleAuditoria() {
    document.getElementById('auditoria-detalle-overlay').classList.remove('open');
}

/**
 * El detalle se guarda como JSON en la BD; aquí se convierte en objeto.
 * Si no se puede leer, devuelve un objeto vacío.
 *
 * @param {string|null} detalle
 * @returns {Object}
 */
function leerDetalle(detalle) {
    if (!detalle) return {};
    try {
        const datos = JSON.parse(detalle);
        return datos && typeof datos === 'object' ? datos : {};
    } catch (e) {
        return {};
    }
}

/**
 * Nombre claro de un campo: "telefono" → "Teléfono", "id_cliente" → "ID cliente".
 *
 * @param {string} campo
 * @returns {string}
 */
function nombreCampo(campo) {
    const nombres = {
        nombre: 'Nombre', apellido: 'Apellido', correo: 'Correo', telefono: 'Teléfono',
        direccion: 'Dirección', precio: 'Precio', duracion: 'Duración', fecha: 'Fecha',
        hora: 'Hora', motivo: 'Motivo', estado: 'Estado', rol: 'Rol', metodo: 'Método de pago',
        cobros: 'Cobros', mes: 'Mes', mascotas: 'Mascotas', comentario: 'Comentario',
        calificacion: 'Calificación', especie: 'Especie', edad: 'Edad', genero: 'Género',
        fecha_inicio: 'Desde', fecha_fin: 'Hasta', disponibilidad: 'Disponibilidad',
        categoria: 'Categoría', nombre_servicio: 'Servicio', nombre_raza: 'Raza',
    };
    if (nombres[campo]) return nombres[campo];
    if (campo.startsWith('id_')) return 'ID ' + campo.slice(3).replace(/_/g, ' ');
    const texto = campo.replace(/_/g, ' ');
    return texto.charAt(0).toUpperCase() + texto.slice(1);
}

/**
 * Convierte un valor a texto para mostrarlo. Las listas (por ejemplo
 * los cobros o las mascotas, que llegan como JSON) se muestran resumidas.
 *
 * @param {*} valor
 * @returns {string}
 */
function valorLegible(valor) {
    if (valor === null || valor === undefined || valor === '') return '—';

    // Cobros de un pago: "Cita #9210: $45.000 · Cita #9211: $20.000"
    const cobros = listaCobros(valor);
    if (cobros.length > 0 && cobros.every(c => c && c.id_cita !== undefined && c.monto !== undefined)) {
        return cobros.map(c => `Cita #${c.id_cita}: ${pesos(c.monto)}`).join(' · ');
    }

    // Algunos campos llegan como texto JSON (cobros, mascotas)
    if (typeof valor === 'string' && /^[\[{]/.test(valor.trim())) {
        try { valor = JSON.parse(valor); } catch (e) { return valor; }
    }

    if (Array.isArray(valor)) {
        return valor.map(item => typeof item === 'object' && item !== null
            ? Object.values(item).join(' · ')
            : String(item)).join(' | ');
    }
    if (typeof valor === 'object') {
        return Object.entries(valor).map(([k, v]) => `${nombreCampo(k)}: ${v}`).join(' · ');
    }
    return String(valor);
}

/**
 * Dibuja debajo de la tabla "Mostrando 21-40 de 134 registros" y los
 * botones de página: anterior, hasta 5 números alrededor de la actual,
 * y siguiente.
 *
 * @param {Object} data - respuesta del servidor (total, pagina, paginas, por_pagina)
 * @returns {void}
 */
function mostrarPaginacionAuditoria(data) {
    const footer = document.getElementById('auditoriaFooter');
    const { total, pagina, paginas, por_pagina } = data;

    const desde = total === 0 ? 0 : (pagina - 1) * por_pagina + 1;
    const hasta = Math.min(pagina * por_pagina, total);

    // Ventana de máximo 5 números centrada en la página actual
    let inicio = Math.max(1, pagina - 2);
    const fin  = Math.min(paginas, inicio + 4);
    inicio     = Math.max(1, fin - 4);

    let botones = '';
    if (paginas > 1) {
        botones += `<button class="page-btn" aria-label="Página anterior" ${pagina === 1 ? 'disabled' : ''}
                        onclick="irPaginaAuditoria(${pagina - 1})"><i class="fa-solid fa-chevron-left"></i></button>`;
        for (let p = inicio; p <= fin; p++) {
            botones += `<button class="page-btn ${p === pagina ? 'active' : ''}"
                            onclick="irPaginaAuditoria(${p})">${p}</button>`;
        }
        botones += `<button class="page-btn" aria-label="Página siguiente" ${pagina === paginas ? 'disabled' : ''}
                        onclick="irPaginaAuditoria(${pagina + 1})"><i class="fa-solid fa-chevron-right"></i></button>`;
    }

    footer.innerHTML = `
        <span class="footer-info">Mostrando ${desde}-${hasta} de ${total} registros</span>
        <div class="pagination">${botones}</div>`;
}

/**
 * "2026-11-30 14:05:00" → "30/11/2026 2:05 PM"
 *
 * @param {string} fecha - fecha y hora de la BD
 * @returns {string}
 */
function formatoFechaAuditoria(fecha) {
    const [dia, hora] = String(fecha || '').split(' ');
    const partes = (dia || '').split('-');
    if (partes.length !== 3) return fecha || '';
    return `${partes[2]}/${partes[1]}/${partes[0]} ${formatoHora12((hora || '').slice(0, 5))}`;
}

/**
 * Lee la lista de cobros de un pago (llega como texto JSON o como lista).
 *
 * @param {*} valor
 * @returns {Array} lista de {id_cita, monto}, o [] si no es una lista
 */
function listaCobros(valor) {
    if (typeof valor === 'string') {
        try { valor = JSON.parse(valor); } catch (e) { return []; }
    }
    return Array.isArray(valor) ? valor : [];
}

/** 45000 → "$45.000" */
function pesos(valor) {
    return '$' + Number(valor || 0).toLocaleString('es-CO');
}

/**
 * Etiqueta de color según el rol (usa los estilos .badge-rol de principal.css).
 *
 * @param {string} rol - 'administrador' | 'peluquero' | 'cliente'
 * @returns {string} HTML de la etiqueta
 */
function etiquetaRol(rol) {
    if (!rol) return '—';   // acción sin sesión de un correo no registrado
    const nombres = { administrador: 'Administrador', peluquero: 'Peluquero', cliente: 'Cliente' };
    const clase = rol === 'administrador' || rol === 'peluquero' ? `badge-rol rol-${rol}` : 'badge';
    return `<span class="${clase}">${escaparHTML(nombres[rol] || rol)}</span>`;
}