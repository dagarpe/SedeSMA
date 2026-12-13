# Control de Participación Sindical (Web en Vivo)

Aplicación web *mobile-first* para el **control de participación y censo en tiempo real** en elecciones sindicales. Funciona 100% en la nube con **base de datos integrada SQLite** (sin configurar ningún servidor de base de datos) y también soporta **MySQL/MariaDB** si se prefiere en OVH.

## Funcionalidades principales

* **Acceso restringido con 3 roles:**
  * **Usuario:** solo puede ver el panel en vivo y consultar el censo.
  * **Representante:** puede ver en vivo y marcar/desmarcar votos (con control de conflictos si dos representantes marcan a la vez).
  * **Administrador:** control total (ver, votar, editar censo, importar/exportar Excel y CSV, crear/aprobar usuarios, ver auditoría, reiniciar votos o purgar censo).
* **Dos modos de registro (combinables):**
  * **Alta manual** por el Administrador.
  * **Auto-registro público** desde `login.php`: las cuentas nuevas quedan **pendientes** hasta que un Administrador las valida y les asigna rol.
* **Censo en vivo:** `Nombre`, `Apellidos`, `DNI`, `Localidad`, `Observaciones`. Buscador instantáneo sin tildes/mayúsculas, filtros por estado y localidad, y sincronización automática cada 4 segundos.
* **Importación y Exportación (`.xlsx` y `.csv`):** plantillas descargables, vista previa previa a importar y 5 informes exportables (*Censo completo, Pendientes, Votantes, Resumen por localidades y Auditoría*).

---

## Opción 1: Probar gratis en la nube con Render Dashboard (2 minutos)

No tienes que ejecutar nada en tu ordenador:

1. Crea un repositorio (puede ser **privado**) en **GitHub** y sube el contenido de esta carpeta.
2. Entra en **Render Dashboard** → **New +** → **Web Service**.
3. Conecta tu repositorio de GitHub:
   * **Runtime:** `Docker` (Render detectará automáticamente el `Dockerfile`).
   * **Region:** `Frankfurt (EU Central)` (Unión Europea).
   * **Instance Type:** `Free`.
4. *(Opcional recomendado para pruebas)* En **Environment Variables**, puedes añadir `AUTO_ADMIN_USER` (`admin`), `AUTO_ADMIN_PASS` (una contraseña de al menos 8 caracteres) y `ELECTION_TITLE`. Así, aunque el plan gratuito se duerma, el usuario administrador estará siempre listo al despertar.
5. Pulsa **Create Web Service**. En ~2 minutos tendrás tu URL `https://tu-app.onrender.com`.
   * Si no pusiste variables de entorno, entra en la URL y completa el instalador en 1 paso dejando seleccionada **Base de datos integrada (SQLite)**.

> **Nota importante sobre Render gratuito:** el plan gratuito duerme el contenedor tras ~15 min sin visitas y reinicia el disco (borra los datos de prueba). Es ideal para probar y enseñar la aplicación; para el **día de las elecciones**, usa **OVH** (o un *Persistent Disk* en Render).

---

## Opción 2: Producción en hosting OVH (recomendada para las elecciones)

1. En tu panel de OVH (**Web Cloud → Alojamientos**), verifica que tienes activo **PHP 8.1, 8.2 o 8.3** y **SSL (Let's Encrypt)**.
2. Sube los archivos de esta carpeta (incluido `.htaccess` y `data/.htaccess`) dentro de `www/` (o la carpeta de tu subdominio) por SFTP/FileZilla o desde el gestor web de OVH.
3. Abre `https://tu-dominio.com/install.php`:
   * **Forma más sencilla:** deja seleccionada **Integrada (SQLite)** — no tienes que crear base de datos MySQL en OVH; el archivo se guarda protegido en `data/elecciones.sqlite` y en OVH es **permanente**.
   * **Si prefieres MySQL de OVH:** selecciona **MySQL / MariaDB** e introduce el host (`tuusuario.mysql.db`), nombre, usuario y contraseña de tu BD OVH.
4. Crea tu primer Administrador, comprueba el acceso en `login.php` y **elimina `install.php`** del servidor por seguridad.

---

## Consejos para el día de las elecciones

* **Ensayo previo:** haz pruebas con los representantes y después usa **Auditoría y Ajustes → Reiniciar marcas de voto** (mantiene todo el censo y deja los votos a cero).
* **Protección de datos (RGPD):** al terminar el proceso electoral, descarga los informes finales en Excel/CSV y utiliza **Purgar censo completo (RGPD)** para eliminar los datos personales del servidor.
