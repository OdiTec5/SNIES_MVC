-- =====================================================================
-- Prevalidador SNIES/HECAA — SNIES_MVC
-- Esquema de base de datos (Fase 2B)
--
-- Este script asume que la base de datos ya existe y está seleccionada
-- (p. ej. `CREATE DATABASE snies_mvc CHARACTER SET utf8mb4 COLLATE
-- utf8mb4_unicode_ci;` y `USE snies_mvc;`), según el nombre configurado
-- en .env (DB_DATABASE). No crea ni elimina la base de datos.
--
-- No inserta datos de negocio (usuarios, instituciones, dependencias,
-- plantillas): el esquema queda limpio.
-- =====================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- =====================================================================
-- instituciones
-- =====================================================================
CREATE TABLE instituciones (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    codigo_snies VARCHAR(20) NOT NULL,
    nombre VARCHAR(200) NOT NULL,
    sigla VARCHAR(50) NULL,
    nit VARCHAR(20) NULL,
    tipo VARCHAR(50) NULL,
    activo TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_instituciones_codigo_snies (codigo_snies)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- =====================================================================
-- dependencias
-- =====================================================================
CREATE TABLE dependencias (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institucion_id BIGINT UNSIGNED NOT NULL,
    nombre VARCHAR(150) NOT NULL,
    sigla VARCHAR(20) NULL,
    descripcion TEXT NULL,
    activo TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_dependencias_institucion_nombre (institucion_id, nombre),
    CONSTRAINT fk_dependencias_institucion
        FOREIGN KEY (institucion_id) REFERENCES instituciones (id)
        ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- =====================================================================
-- roles
-- =====================================================================
CREATE TABLE roles (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    nombre VARCHAR(50) NOT NULL,
    slug VARCHAR(50) NOT NULL,
    descripcion TEXT NULL,
    UNIQUE KEY uq_roles_nombre (nombre),
    UNIQUE KEY uq_roles_slug (slug)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- =====================================================================
-- permisos
-- =====================================================================
CREATE TABLE permisos (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    nombre VARCHAR(50) NOT NULL,
    slug VARCHAR(50) NOT NULL,
    grupo VARCHAR(50) NULL,
    UNIQUE KEY uq_permisos_nombre (nombre),
    UNIQUE KEY uq_permisos_slug (slug)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- =====================================================================
-- modulos (catálogo global de plataforma, sin vínculo institucional)
-- =====================================================================
-- "AJUSTE ADMINISTRATIVO — Asociar módulos con dependencias": dependencia_id
-- es una etiqueta ADMINISTRATIVA opcional (p. ej. qué oficina coordina ese
-- módulo de reporte) — NUNCA restringe qué instituciones pueden usar el
-- módulo. El catálogo sigue siendo global/compartido (usuario_modulo sigue
-- siendo el único mecanismo real de autorización por institución/usuario,
-- sin ningún cambio); por eso la columna es NULL por defecto y NULLABLE:
-- un módulo puede no tener ninguna dependencia administrativa asociada.
CREATE TABLE modulos (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    nombre VARCHAR(100) NOT NULL,
    slug VARCHAR(100) NOT NULL,
    descripcion TEXT NULL,
    icono VARCHAR(50) NULL,
    orden INT NOT NULL DEFAULT 0,
    activo TINYINT(1) NOT NULL DEFAULT 1,
    dependencia_id BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_modulos_nombre (nombre),
    UNIQUE KEY uq_modulos_slug (slug),
    KEY idx_modulos_activo_orden (activo, orden),
    KEY idx_modulos_dependencia (dependencia_id),
    CONSTRAINT fk_modulos_dependencia
        FOREIGN KEY (dependencia_id) REFERENCES dependencias (id)
        ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- =====================================================================
-- usuario_modulo (Sprint 4P)
-- =====================================================================
-- Relación persistente entre usuarios y los módulos que tienen
-- autorizados para el "espacio de trabajo" por módulo (consultar
-- plantillas oficiales, cargar archivos diligenciados, ver el historial
-- compartido del módulo). Mismo estilo exacto que usuario_rol (clave
-- primaria compuesta, mismo patrón de FK en cascada).
--
-- Deliberadamente SIN datos iniciales: no se asigna ningún módulo a
-- ningún usuario existente por esta migración — eso sería inventar una
-- asignación (ver Sprint 4P, sección 6). Un administrador debe asignar
-- explícitamente desde la pantalla nueva en Configuración > Módulos.
--
-- Esto es independiente de los permisos globales existentes
-- (modulos.ver/gestionar, plantillas.ver/gestionar, etc.): esta tabla NO
-- sustituye esos permisos ni los administrativos de /modulos y
-- /admin/plantillas, que siguen funcionando exactamente igual que antes.
-- Gobierna únicamente el nuevo espacio de trabajo operativo en /mis-modulos.
CREATE TABLE usuario_modulo (
    user_id BIGINT UNSIGNED NOT NULL,
    modulo_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, modulo_id),
    KEY idx_usuario_modulo_modulo (modulo_id),
    CONSTRAINT fk_usuario_modulo_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_usuario_modulo_modulo
        FOREIGN KEY (modulo_id) REFERENCES modulos (id)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- =====================================================================
-- periodos
-- =====================================================================
CREATE TABLE periodos (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    nombre VARCHAR(20) NOT NULL,
    anio SMALLINT UNSIGNED NOT NULL,
    semestre TINYINT UNSIGNED NOT NULL,
    activo TINYINT(1) NOT NULL DEFAULT 0,
    fecha_inicio DATE NULL,
    fecha_fin DATE NULL,
    UNIQUE KEY uq_periodos_nombre (nombre)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- =====================================================================
-- estados
-- =====================================================================
CREATE TABLE estados (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    nombre VARCHAR(30) NOT NULL,
    color CHAR(7) NULL,
    UNIQUE KEY uq_estados_nombre (nombre)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- =====================================================================
-- users
-- =====================================================================
CREATE TABLE users (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institucion_id BIGINT UNSIGNED NULL,
    dependencia_id BIGINT UNSIGNED NULL,
    nombre VARCHAR(150) NOT NULL,
    email VARCHAR(150) NOT NULL,
    password VARCHAR(255) NOT NULL,
    activo TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_users_email (email),
    KEY idx_users_institucion (institucion_id),
    KEY idx_users_dependencia (dependencia_id),
    CONSTRAINT fk_users_institucion
        FOREIGN KEY (institucion_id) REFERENCES instituciones (id)
        ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT fk_users_dependencia
        FOREIGN KEY (dependencia_id) REFERENCES dependencias (id)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- =====================================================================
-- solicitudes_registro (Sprint "Consolidación de gestión de usuarios")
-- =====================================================================
-- Solicitud de cuenta hecha por una persona sin sesión, vía el enlace de
-- "Registro público". NO es una cuenta: hasta que un administrador la
-- aprueba, no existe ninguna fila en `users` ni es posible iniciar
-- sesión. La contraseña se guarda ya hasheada desde el momento de la
-- solicitud (nunca en texto plano) para no tener que volver a pedirla al
-- aprobar. `usuario_creado_id` queda NULL hasta la aprobación, momento en
-- el que se enlaza con la fila de `users` recién creada — así queda
-- trazable qué solicitud originó qué cuenta sin inventar una columna
-- nueva en `users`.
CREATE TABLE solicitudes_registro (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institucion_id BIGINT UNSIGNED NULL,
    dependencia_id BIGINT UNSIGNED NULL,
    nombre VARCHAR(150) NOT NULL,
    email VARCHAR(150) NOT NULL,
    password VARCHAR(255) NOT NULL,
    mensaje TEXT NULL,
    estado VARCHAR(20) NOT NULL DEFAULT 'pendiente',
    motivo_rechazo TEXT NULL,
    revisado_por BIGINT UNSIGNED NULL,
    revisado_at DATETIME NULL,
    usuario_creado_id BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_solicitudes_estado (estado),
    KEY idx_solicitudes_email (email),
    KEY idx_solicitudes_institucion (institucion_id),
    KEY idx_solicitudes_dependencia (dependencia_id),
    CONSTRAINT fk_solicitudes_institucion
        FOREIGN KEY (institucion_id) REFERENCES instituciones (id)
        ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT fk_solicitudes_dependencia
        FOREIGN KEY (dependencia_id) REFERENCES dependencias (id)
        ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT fk_solicitudes_revisor
        FOREIGN KEY (revisado_por) REFERENCES users (id)
        ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT fk_solicitudes_usuario_creado
        FOREIGN KEY (usuario_creado_id) REFERENCES users (id)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- =====================================================================
-- rol_permiso (pivote)
-- =====================================================================
CREATE TABLE rol_permiso (
    rol_id BIGINT UNSIGNED NOT NULL,
    permiso_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (rol_id, permiso_id),
    KEY idx_rol_permiso_permiso (permiso_id),
    CONSTRAINT fk_rol_permiso_rol
        FOREIGN KEY (rol_id) REFERENCES roles (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_rol_permiso_permiso
        FOREIGN KEY (permiso_id) REFERENCES permisos (id)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- =====================================================================
-- usuario_rol (pivote)
-- =====================================================================
CREATE TABLE usuario_rol (
    user_id BIGINT UNSIGNED NOT NULL,
    rol_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, rol_id),
    KEY idx_usuario_rol_rol (rol_id),
    CONSTRAINT fk_usuario_rol_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_usuario_rol_rol
        FOREIGN KEY (rol_id) REFERENCES roles (id)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- =====================================================================
-- plantillas
-- =====================================================================
CREATE TABLE plantillas (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    modulo_id BIGINT UNSIGNED NOT NULL,
    nombre VARCHAR(150) NOT NULL,
    slug VARCHAR(150) NULL,
    descripcion TEXT NULL,
    activa TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_plantillas_modulo_nombre (modulo_id, nombre),
    CONSTRAINT fk_plantillas_modulo
        FOREIGN KEY (modulo_id) REFERENCES modulos (id)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- =====================================================================
-- plantilla_versiones
-- =====================================================================
CREATE TABLE plantilla_versiones (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    plantilla_id BIGINT UNSIGNED NOT NULL,
    version VARCHAR(20) NOT NULL,
    nombre_archivo_original VARCHAR(255) NULL,
    archivo_path VARCHAR(500) NULL,
    mime_type VARCHAR(100) NULL,
    tamano_bytes BIGINT UNSIGNED NULL,
    hash CHAR(64) NULL,
    fecha_publicacion DATE NULL,
    activa TINYINT(1) NOT NULL DEFAULT 1,
    notas TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_plantilla_versiones_plantilla_version (plantilla_id, version),
    KEY idx_plantilla_versiones_plantilla_activa (plantilla_id, activa),
    CONSTRAINT fk_plantilla_versiones_plantilla
        FOREIGN KEY (plantilla_id) REFERENCES plantillas (id)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- =====================================================================
-- conceptos
-- =====================================================================
CREATE TABLE conceptos (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    codigo VARCHAR(20) NOT NULL,
    nombre VARCHAR(150) NOT NULL,
    definicion TEXT NOT NULL,
    descripcion TEXT NULL,
    fuente VARCHAR(200) NULL,
    activo TINYINT(1) NOT NULL DEFAULT 1,
    UNIQUE KEY uq_conceptos_codigo (codigo)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- =====================================================================
-- documentos_ayuda
-- =====================================================================
CREATE TABLE documentos_ayuda (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    titulo VARCHAR(200) NOT NULL,
    tipo VARCHAR(50) NULL,
    descripcion TEXT NULL,
    nombre_archivo_original VARCHAR(255) NULL,
    archivo_path VARCHAR(500) NULL,
    url_oficial VARCHAR(500) NULL,
    mime_type VARCHAR(100) NULL,
    tamano_bytes BIGINT UNSIGNED NULL,
    hash CHAR(64) NULL,
    version VARCHAR(20) NULL,
    fecha_publicacion DATE NULL,
    activo TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_documentos_ayuda_tipo (tipo),
    KEY idx_documentos_ayuda_activo (activo)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- =====================================================================
-- configuraciones
-- =====================================================================
CREATE TABLE configuraciones (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    clave VARCHAR(100) NOT NULL,
    valor TEXT NULL,
    tipo VARCHAR(20) NOT NULL DEFAULT 'string',
    descripcion TEXT NULL,
    editable TINYINT(1) NOT NULL DEFAULT 1,
    updated_at DATETIME NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_configuraciones_clave (clave)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- =====================================================================
-- cargas
-- =====================================================================
CREATE TABLE cargas (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    plantilla_version_id BIGINT UNSIGNED NOT NULL,
    periodo_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    institucion_id BIGINT UNSIGNED NOT NULL,
    dependencia_id BIGINT UNSIGNED NULL,
    estado_id BIGINT UNSIGNED NOT NULL,
    nombre_archivo_original VARCHAR(255) NOT NULL,
    archivo_path VARCHAR(500) NOT NULL,
    mime_type VARCHAR(100) NULL,
    tamano_bytes BIGINT UNSIGNED NULL,
    hash CHAR(64) NULL,
    observaciones TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_cargas_estado (estado_id),
    KEY idx_cargas_institucion_periodo (institucion_id, periodo_id),
    KEY idx_cargas_user_created (user_id, created_at),
    KEY idx_cargas_plantilla_version_periodo (plantilla_version_id, periodo_id),
    KEY idx_cargas_dependencia (dependencia_id),
    CONSTRAINT fk_cargas_plantilla_version
        FOREIGN KEY (plantilla_version_id) REFERENCES plantilla_versiones (id)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_cargas_periodo
        FOREIGN KEY (periodo_id) REFERENCES periodos (id)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_cargas_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_cargas_institucion
        FOREIGN KEY (institucion_id) REFERENCES instituciones (id)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_cargas_dependencia
        FOREIGN KEY (dependencia_id) REFERENCES dependencias (id)
        ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT fk_cargas_estado
        FOREIGN KEY (estado_id) REFERENCES estados (id)
        ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- =====================================================================
-- actividad_log
-- =====================================================================
CREATE TABLE actividad_log (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NULL,
    accion VARCHAR(50) NOT NULL,
    subject_type VARCHAR(100) NULL,
    subject_id BIGINT UNSIGNED NULL,
    ip VARCHAR(45) NULL,
    descripcion TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_actividad_log_accion (accion),
    KEY idx_actividad_log_subject (subject_type, subject_id),
    KEY idx_actividad_log_user_created (user_id, created_at),
    CONSTRAINT fk_actividad_log_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- subject_type / subject_id son referencia polimórfica de aplicación:
-- deliberadamente SIN FK, para que el registro de actividad sobreviva
-- aunque la entidad referenciada sea eliminada después.

-- =====================================================================
-- prevalidaciones (Fase 6 — historial de ejecuciones del motor)
-- =====================================================================
CREATE TABLE prevalidaciones (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    carga_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    estado VARCHAR(30) NOT NULL,
    total_errores INT UNSIGNED NOT NULL DEFAULT 0,
    total_advertencias INT UNSIGNED NOT NULL DEFAULT 0,
    fecha_inicio DATETIME NOT NULL,
    fecha_fin DATETIME NULL,
    duracion_ms INT UNSIGNED NULL,
    version_motor VARCHAR(30) NULL,
    mensaje_error TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_prevalidaciones_carga (carga_id),
    KEY idx_prevalidaciones_user (user_id),
    KEY idx_prevalidaciones_carga_created (carga_id, created_at),
    KEY idx_prevalidaciones_estado (estado),
    CONSTRAINT fk_prevalidaciones_carga
        FOREIGN KEY (carga_id) REFERENCES cargas (id)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_prevalidaciones_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Sin UNIQUE sobre carga_id: una misma carga puede prevalidarse varias
-- veces (historial de ejecuciones, nunca se sobrescribe la anterior).
-- estado usa valores de aplicación: EN_PROCESO, COMPLETADA, ERROR_TECNICO
-- (COMPLETADA se usa también cuando total_errores > 0: los errores de
-- datos encontrados en el Excel NO son un fallo de la ejecución).

-- =====================================================================
-- prevalidacion_detalles (Fase 6 — errores/advertencias de cada ejecución)
-- =====================================================================
CREATE TABLE prevalidacion_detalles (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    prevalidacion_id BIGINT UNSIGNED NOT NULL,
    tipo VARCHAR(20) NOT NULL,
    codigo VARCHAR(100) NOT NULL,
    categoria VARCHAR(30) NOT NULL,
    hoja VARCHAR(150) NULL,
    fila INT UNSIGNED NULL,
    celda VARCHAR(10) NULL,
    columna VARCHAR(100) NULL,
    campo VARCHAR(150) NULL,
    mensaje TEXT NOT NULL,
    valor_actual TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_prevalidacion_detalles_prevalidacion (prevalidacion_id),
    KEY idx_prevalidacion_detalles_tipo (tipo),
    KEY idx_prevalidacion_detalles_codigo (codigo),
    KEY idx_prevalidacion_detalles_categoria (categoria),
    CONSTRAINT fk_prevalidacion_detalles_prevalidacion
        FOREIGN KEY (prevalidacion_id) REFERENCES prevalidaciones (id)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- celda (Sprint 4H.1): referencia de Excel (p. ej. "F3") calculada por
-- FormatValidator a partir de la posición real de la columna en la fila
-- adaptada, para que el usuario pueda ubicar la celda exacta. NULL para
-- errores que no provienen de FormatValidator (estructura, completitud,
-- consistencia, participante) — no se inventó una celda para ellos.

-- tipo: 'error' | 'advertencia' (deriva de ValidationError::$severity).
-- codigo/categoria/hoja/fila/mensaje/valor_actual mapean directamente a
-- ValidationError::$code/$category/$sheet/$row/$message/$value. columna
-- y campo hoy coinciden (el motor no distingue letra de columna física
-- de nombre lógico de encabezado); se guardan ambos para no tener que
-- alterar el esquema si esa distinción se introduce más adelante.
-- CASCADE: los detalles no tienen sentido sin su prevalidación.
-- No almacena el Excel ni stack traces — eso permanece en storage/logs/.

-- =====================================================================
-- mensajes (mensajería interna: bandeja de entrada/enviados + avisos
-- automáticos del sistema cuando una prevalidación encuentra errores)
-- =====================================================================
CREATE TABLE mensajes (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    remitente_id BIGINT UNSIGNED NULL,
    destinatario_id BIGINT UNSIGNED NOT NULL,
    asunto VARCHAR(200) NOT NULL,
    cuerpo TEXT NOT NULL,
    leido TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_mensajes_destinatario_leido_created (destinatario_id, leido, created_at),
    KEY idx_mensajes_remitente_created (remitente_id, created_at),
    CONSTRAINT fk_mensajes_remitente
        FOREIGN KEY (remitente_id) REFERENCES users (id)
        ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT fk_mensajes_destinatario
        FOREIGN KEY (destinatario_id) REFERENCES users (id)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- remitente_id NULL representa un mensaje generado por el sistema (p. ej.
-- el aviso automático cuando una prevalidación encuentra errores), sin
-- necesidad de una columna "origen" aparte. ON DELETE SET NULL en
-- remitente_id preserva el mensaje si el remitente humano es eliminado;
-- ON DELETE CASCADE en destinatario_id porque un mensaje sin destinatario
-- no tiene sentido (es la bandeja de un usuario que ya no existe).

-- =====================================================================
-- participantes (Sprint 4C — fuente maestra de participantes por
-- institución, usada por el futuro validador transversal que confirmará
-- que ID_PARTICIPANTE + NUM_DOCUMENTO de otras plantillas ya existen
-- aquí). Solo esquema: esta fase NO importa los ~170 000 registros
-- reales ni crea el validador — eso es Sprint 4E/4F.
-- =====================================================================
CREATE TABLE participantes (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institucion_id BIGINT UNSIGNED NULL,
    id_participante VARCHAR(50) NOT NULL,
    num_documento VARCHAR(30) NOT NULL,
    primer_nombre VARCHAR(100) NOT NULL,
    segundo_nombre VARCHAR(100) NULL,
    primer_apellido VARCHAR(100) NOT NULL,
    segundo_apellido VARCHAR(100) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_participantes_institucion_id_doc (institucion_id, id_participante, num_documento),
    KEY idx_participantes_institucion_documento (institucion_id, num_documento),
    KEY idx_participantes_num_documento (num_documento),
    CONSTRAINT fk_participantes_institucion
        FOREIGN KEY (institucion_id) REFERENCES instituciones (id)
        ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- id_participante y num_documento son VARCHAR deliberadamente (nunca
-- numérico): son identificadores, no cantidades, y deben poder conservar
-- ceros a la izquierda o formatos no numéricos si el archivo fuente los
-- trae así. NO hay UNIQUE sobre id_participante por sí solo: el archivo
-- real auditado en Sprint 4A tiene 21 740 casos de un mismo
-- ID_PARTICIPANTE con más de un NUM_DOCUMENTO (p. ej. tránsito de
-- Tarjeta de Identidad a Cédula de Ciudadanía) — es un caso válido, no
-- un error de datos. La clave de identidad real es la tripleta
-- (institucion_id, id_participante, num_documento).
--
-- institucion_id es NULLABLE desde Sprint 4F: la plantilla oficial
-- "Participantes uno a uno" (fuente maestra, ~170K filas) NO tiene ninguna
-- columna de institución en el archivo real — es un maestro nacional, no
-- un listado por institución. institucion_id = NULL identifica esas filas
-- del maestro global; un valor concreto queda reservado para un futuro
-- listado de participantes reportado por una institución específica (no
-- usado todavía). Se comprobó (Sprint 4F) que MariaDB no aplica la
-- restricción UNIQUE entre filas que comparten NULL en institucion_id
-- (cada NULL se trata como distinto): la deduplicación de las filas del
-- maestro se hace en la aplicación (ParticipanteImportService), no en la
-- base de datos. La FK sigue vigente para filas con institución real.
--
-- idx_participantes_num_documento (Sprint 4F): la validación transversal
-- por documento (¿existe este NUM_DOCUMENTO en Participantes?) es una
-- búsqueda GLOBAL, sin institución — el índice compuesto existente
-- (institucion_id, num_documento) no sirve para esa consulta porque la
-- columna líder no participa en el filtro.
--
-- NO se agrega columna de trazabilidad hacia `cargas` (carga_origen_id):
-- sigue sin resolverse (ver Sprint 4C/4E), no se resolvió en Sprint 4F
-- porque no era indispensable para la regla funcional de este sprint
-- (existencia de documento, no trazabilidad de origen).

-- =====================================================================
-- intentos_login
-- =====================================================================
-- Sprint de seguridad "Corrección de IDOR, fuerza bruta, columnas
-- duplicadas y encabezados repetidos", Hallazgo 2: limitación de

-- intentos de login (correo normalizado + IP). Única tabla nueva de ese

-- sprint — justificación: el límite debe funcionar entre procesos y
-- peticiones distintas (nunca solo en $_SESSION, que es por navegador),
-- y `actividad_log` no sirve como mecanismo de EXIGENCIA del límite
-- (sigue usándose, sin cambios, como registro/auditoría informativa):
-- no tiene el correo normalizado cuando la cuenta no existe (su
-- user_id queda NULL), y escanear esa tabla —que crece con TODA la
-- actividad de la aplicación, no solo logins— en cada intento sería
-- además una consulta cara. Una sola tabla, reutilizada para las DOS
-- dimensiones del límite (una fila con identificador 'email:...', otra
-- con identificador 'ip:...'), en vez de dos tablas separadas.

--
-- Recuperada en el sprint correctivo "Restauración del control de
-- fuerza bruta..." desde `origin/main` (commit 1425d61, rama `prueba`
-- ya fusionada ahí) — definición copiada verbatim, sin cambios: esta
-- rama `main` nunca había llegado a tenerla porque estaba 2 commits
-- detrás de `origin/main` cuando se implementó el rediseño del login.
-- La tabla física ya existía en la base de datos compartida (creada
-- durante ese trabajo previo en `prueba`); esta sentencia solo pone el
-- esquema de esta rama al día con esa realidad, no crea nada nuevo en
-- la base de datos.

CREATE TABLE intentos_login (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    identificador VARCHAR(191) NOT NULL, -- 'email:<correo normalizado>' o 'ip:<direccion>'
    intentos INT UNSIGNED NOT NULL DEFAULT 1,
    primer_intento_at DATETIME NOT NULL,
    ultimo_intento_at DATETIME NOT NULL,
    bloqueado_hasta DATETIME NULL,
    UNIQUE KEY uq_intentos_login_identificador (identificador)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;


-- =====================================================================
-- password_resets (Sprint "Rediseño institucional del login...")
-- =====================================================================
-- Única tabla nueva de este sprint — autorizada explícitamente por el
-- usuario tras confirmar que el esquema no tenía ninguna columna/tabla
-- reutilizable para un token de recuperación de contraseña de un solo
-- uso. No modifica `users` ni ninguna otra tabla existente.
--
-- Guarda únicamente el HASH del token (sha256), nunca el token en texto
-- plano — el valor real solo existe en el enlace enviado por correo y en
-- memoria durante la petición que lo genera/valida (ver
-- PasswordResetService). `email` es un VARCHAR libre (no FK a `users`):
-- comparar por valor de correo, sin relación referencial, evita que un
-- error de FK (o su ausencia) delate si el correo existe o no. Un
-- usuario puede tener varias filas (solicitudes repetidas); las
-- anteriores no usadas se invalidan (used_at) al generar una nueva,
-- pero no se eliminan — conservan trazabilidad para auditoría.
CREATE TABLE password_resets (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(150) NOT NULL,
    token_hash CHAR(64) NOT NULL,
    ip VARCHAR(45) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at DATETIME NOT NULL,
    used_at DATETIME NULL DEFAULT NULL,
    UNIQUE KEY uq_password_resets_token_hash (token_hash),
    KEY idx_password_resets_email (email)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;


SET FOREIGN_KEY_CHECKS = 1;
