-- =====================================================================
--  Molde de bot de WhatsApp — esquema genérico (MySQL / MariaDB)
--  recursos = lo que se reserva (canchas, peluqueros, estaciones)
--  reservas = las reservas de los clientes
--  bot_*    = el estado de las conversaciones
--  Ejecutar:  mysql -u <user> -p <basededatos> < setup.template.sql
--
--  MySQL y no PostgreSQL porque el hosting compartido donde van los
--  clientes (Hostinger) solo ofrece MySQL: Postgres ahí exige un VPS.
--
--  Las cinco primeras tablas son IDÉNTICAS a las de paginas-negocios, a
--  propósito: un negocio que compre la página y el bot puede apuntar los dos
--  a esta misma base, y entonces un turno tomado por WhatsApp desaparece del
--  sitio web en el acto.
-- =====================================================================

-- El acceso al panel NO vive en la base: es una única contraseña por negocio,
-- guardada como hash en includes/secrets.php (fuera del repositorio).
CREATE TABLE IF NOT EXISTS recursos (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  nombre        VARCHAR(100) NOT NULL,
  tipo          VARCHAR(30)  DEFAULT 'recurso',
  categoria     VARCHAR(30),
  dias          VARCHAR(20)  DEFAULT '1,2,3,4,5,6,7',
  hora_inicio   TIME         DEFAULT '09:00:00',
  hora_fin      TIME         DEFAULT '23:00:00',
  UNIQUE KEY recursos_nombre_uq (nombre)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS reservas (
  id              INT AUTO_INCREMENT PRIMARY KEY,
  recurso_id      INT,
  cliente_nombre  VARCHAR(150) NOT NULL,
  cliente_email   VARCHAR(150),
  telefono        VARCHAR(20),
  fecha           DATE NOT NULL,
  hora            TIME NOT NULL,
  notas           TEXT,
  extra           JSON,                          -- campos custom por rubro
  estado          VARCHAR(20) DEFAULT 'activo',  -- activo / cancelado
  cancelado_por   VARCHAR(20),                   -- 'cliente' / 'negocio'
  codigo_reserva  VARCHAR(20) NOT NULL,
  created_at      DATETIME DEFAULT CURRENT_TIMESTAMP,

  -- Lo que evita el sobreturno. En PostgreSQL esto era un índice parcial
  -- (UNIQUE ... WHERE estado='activo'), que MySQL no tiene. El reemplazo se
  -- apoya en que un índice único ignora las filas con NULL: la columna vale 1
  -- mientras la reserva está activa —y entonces el slot es único— y pasa a
  -- NULL al cancelarse, liberando el horario sin borrar el historial.
  slot_activo     TINYINT GENERATED ALWAYS AS (IF(estado = 'activo', 1, NULL)) STORED,

  UNIQUE KEY reservas_codigo_uq (codigo_reserva),
  UNIQUE KEY reservas_slot_activo_uq (recurso_id, fecha, hora, slot_activo),
  KEY reservas_recurso_fecha_idx (recurso_id, fecha),
  CONSTRAINT reservas_recurso_fk FOREIGN KEY (recurso_id) REFERENCES recursos(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS bloqueos (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  recurso_id  INT,
  fecha       DATE NOT NULL,
  hora_inicio TIME,
  hora_fin    TIME,
  tipo        VARCHAR(20) NOT NULL,              -- 'dia_completo' / 'horario'
  KEY bloqueos_recurso_fecha_idx (recurso_id, fecha),
  CONSTRAINT bloqueos_recurso_fk FOREIGN KEY (recurso_id) REFERENCES recursos(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS bloqueos_rango (
  id           INT AUTO_INCREMENT PRIMARY KEY,
  recurso_id   INT,
  fecha_inicio DATE NOT NULL,
  fecha_fin    DATE NOT NULL,
  motivo       VARCHAR(150),
  created_at   DATETIME DEFAULT CURRENT_TIMESTAMP,
  KEY bloqueos_rango_recurso_idx (recurso_id, fecha_inicio, fecha_fin),
  CONSTRAINT bloqueos_rango_recurso_fk FOREIGN KEY (recurso_id) REFERENCES recursos(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS configuracion_recurso (
  id                   INT AUTO_INCREMENT PRIMARY KEY,
  recurso_id           INT,
  titulo               VARCHAR(200),
  precio               DECIMAL(10,2) DEFAULT 0,
  mp_access_token      VARCHAR(255),
  pagos_online_activos TINYINT(1) DEFAULT 0,
  UNIQUE KEY configuracion_recurso_uq (recurso_id),
  CONSTRAINT configuracion_recurso_fk FOREIGN KEY (recurso_id) REFERENCES recursos(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
--  Tablas propias del bot
-- =====================================================================

-- Dónde va cada conversación. La clave es el teléfono: WhatsApp no tiene
-- sesiones, cada mensaje llega suelto y hay que recordar en qué paso quedó.
CREATE TABLE IF NOT EXISTS bot_sesiones (
  telefono      VARCHAR(20) PRIMARY KEY,
  paso          VARCHAR(40)  NOT NULL DEFAULT 'inicio',
  datos         JSON,                  -- lo elegido hasta ahora
  nombre        VARCHAR(150),          -- se recuerda entre conversaciones
  actualizado   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY bot_sesiones_actualizado_idx (actualizado)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Los mensajes que ya se procesaron.
-- Meta reenvía el mismo mensaje si no recibe un 200 a tiempo. Sin esta tabla,
-- un reintento vuelve a correr la conversación y puede crear la reserva dos
-- veces. El id de WhatsApp es único, así que la clave primaria alcanza:
-- si el INSERT choca, el mensaje ya se atendió y se descarta.
CREATE TABLE IF NOT EXISTS bot_mensajes (
  wa_message_id VARCHAR(128) PRIMARY KEY,
  telefono      VARCHAR(20),
  recibido      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY bot_mensajes_recibido_idx (recibido)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Intentos fallidos de entrar al panel, por IP.
-- La contraseña del panel es corta y memorable porque la tipea el dueño; eso
-- solo es defendible si probarlas a mano no rinde. Va en la base y no en la
-- sesión: una sesión se descarta borrando la cookie.
CREATE TABLE IF NOT EXISTS admin_intentos (
  ip        VARCHAR(45) PRIMARY KEY,
  intentos  INT NOT NULL DEFAULT 0,
  ultimo    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ===== RECURSOS DEL NEGOCIO: la skill armar-bot inserta acá =====
-- (ejemplo)
-- INSERT INTO recursos (nombre, hora_inicio, hora_fin) VALUES
--   ('Cancha 1', '09:00', '24:00');
