# Despliegue en HostGator (cPanel, hosting compartido)

## 1. Preparar en local
```
composer install --no-dev --optimize-autoloader
```
Comprimir el proyecto **incluyendo `vendor/`** (HostGator compartido normalmente no trae Composer) y **sin** `.env`, `.git`, `tests/`.

## 2. PHP (cPanel → MultiPHP Manager)
- PHP 8.1 o superior para el dominio.
- Extensiones (MultiPHP INI Editor / Select PHP Version): `pdo_mysql`, `mbstring`, `zip`, `gd`, `xml`, `xmlwriter`, `simplexml`, `fileinfo`, `iconv`.

## 3. Base de datos (cPanel → MySQL Databases)
1. Crear base y usuario (quedan como `cuenta_nombre`), asignar **todos los privilegios**.
2. phpMyAdmin → importar los `.sql` de `database/`.

## 4. Subir archivos — dos opciones
**A (recomendada, más segura):** subir el proyecto a `/home/CUENTA/snies/` (fuera de `public_html`) y dejar que el dominio/subdominio apunte a `snies/public` (cPanel → Domains → Document Root). 

**B (subcarpeta):** subir todo a `public_html/snies/`. Los `.htaccess` incluidos reescriben a `public/` y bloquean `config`, `nucleo`, `vendor`, `storage`, `.env`, etc. Accesible en `https://dominio.com/snies/`.

## 5. Configuración
- Copiar `.env.hostgator.example` a `.env` y completar (APP_URL, DB_*, MAIL_*). `APP_DEBUG=false`.
- Permisos: carpetas `storage/` y subcarpetas 755 (775 si falla la escritura); `.env` 640/600.
- `public/.user.ini` ajusta límites de subida (20 MB) y memoria (256 MB); puede tardar unos minutos en aplicarse.

## 6. Verificación
- `https://dominio.com/snies/` carga el login (sin 403).
- Probar `https://dominio.com/snies/.env` y `/snies/vendor/autoload.php` → deben dar 403.
- Errores: `storage/logs/app.log`.

## Notas
- HTTPS se fuerza en el `.htaccess` raíz (en localhost no).
- Correo: usa `mail()`; el remitente debe ser del propio dominio para no caer en spam.
