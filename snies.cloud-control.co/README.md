# Prevalidador SNIES/HECAA — SNIES_MVC

Aplicación web institucional en PHP MVC (sin framework) para la prevalidación
básica de plantillas Excel SNIES/HECAA antes del cargue oficial.

Este proyecto **no reemplaza** a SNIES/HECAA ni certifica que un archivo será
aprobado por esas plataformas: solo realiza prevalidaciones básicas de
formato, completitud, estructura y consistencia entre hojas.

## Estado actual

Fase 0 (esqueleto MVC) + Fase 1 (motor de prevalidación) completadas.
Todavía **no** hay autenticación, usuarios, CRUD, dashboard, landing
definitiva ni las plantillas reales — se incorporarán en fases posteriores.

## Requisitos

- PHP >= 8.1 con extensión `pdo_mysql`.
- Composer.
- Apache (XAMPP) con `mod_rewrite` habilitado.
- MySQL/MariaDB (a partir de la Fase 2).

## Instalación local (XAMPP)

1. Ubicar el proyecto en `C:\xampp\htdocs\SNIES_MVC`.
2. Instalar dependencias:
   ```
   composer install
   ```
3. Copiar `.env.example` a `.env` y ajustar credenciales si es necesario.
4. Abrir en el navegador:
   ```
   http://localhost/SNIES_MVC/public/
   ```

## Pruebas

```
vendor/bin/phpunit
```

## Estructura del proyecto

```
SNIES_MVC/
├── config/              Configuración de entorno y rutas (app.php, database.php, routes.php)
├── controlador/          Controladores
├── modelo/               Modelos (PDO)
├── nucleo/               Núcleo del framework interno (Router, Controller, View, Database, Env)
├── servicio/
│   └── prevalidacion/    Motor genérico de prevalidación
│       ├── validators/
│       └── definiciones/
├── vista/                 Vistas (PHP plano)
├── database/             Esquema SQL (a partir de la Fase 2)
├── public/               Document root de Apache (front controller, assets)
├── storage/               Plantillas, cargas, reportes y logs
├── tests/                 Pruebas PHPUnit
└── composer.json
```

Acceso HTTP directo: solo `public/` es servible. Un `.htaccess` en la raíz
del proyecto bloquea el acceso directo a todo lo demás (código fuente,
`config/`, `storage/`, `.env`, etc.) mientras el proyecto se ejecute como
subcarpeta de `htdocs` en lugar de tener su propio VirtualHost.

## Motor de prevalidación

El motor (`Servicio\Prevalidacion`) es genérico: recibe los datos leídos
de un Excel y una **definición de plantilla** (array con hojas, columnas,
reglas y relaciones) y ejecuta 4 validadores independientes:

- **Estructura**: hojas y columnas esperadas.
- **Completitud**: campos obligatorios vacíos.
- **Formato**: tipo de dato, longitud máxima, espacios, valores permitidos.
- **Consistencia**: referencias entre hojas (p. ej. un código de detalle que
  debe existir en la hoja principal).

`Servicio\Prevalidacion\Definiciones\DemoTemplate` es una plantilla
**técnica** usada solo para probar el motor; no representa una plantilla
SNIES/HECAA real. Las definiciones reales se construirán en una fase
posterior.

## Origen del motor de prevalidación

La lógica de `PrevalidationEngine`, `PrevalidationResult`, `ValidationError`
y los 4 validadores fue migrada, conservando su comportamiento, desde el
proyecto de referencia en Laravel `GuiaSnies-laravel` (no modificado por esta
migración), adaptando únicamente el namespace a PSR-4 sin dependencias de
Laravel/Illuminate.
