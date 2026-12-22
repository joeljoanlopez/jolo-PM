# jolo-PM

Tablero kanban del progreso de mis proyectos, **leído de las casillas de sus
markdowns**. No es un gestor de tareas: no tiene tareas propias ni escribe en
los repos. Los markdowns son la fuente de verdad; jolo-PM solo los interpreta.

```
docs/plan/E03-github.md                       Por hacer   En curso   En revisión   Hecho
- [x] Puerto SourceHost            ──────►                            ┌──────────┐
- [x] Adaptador GitHub                                                │ E03  5/5 │
- [x] Caché de blobs                                                  └──────────┘
```

## Cómo decide la columna

Cada fichero seguido es una tarjeta (o cada sección `##`, si el proyecto agrupa
por sección). Su columna sale de sus casillas:

| Columna | Cuándo |
| --- | --- |
| **Por hacer** | ninguna casilla marcada en la rama principal ni en ramas recientes |
| **En curso** | alguna marcada, no todas; o alguna marcada solo en una rama reciente sin PR |
| **En revisión** | una PR abierta contra la rama principal marca casillas del fichero, o lo crea |
| **Hecho** | todas marcadas en la rama principal |

El flujo de trabajo no cambia: marcas la casilla en tu rama junto con el código
→ la tarjeta enseña la tarea *en curso en la rama*; abres la PR → pasa a *En
revisión*; haces merge → *En curso* o *Hecho*.

**Trabajo fuera de la rama principal.**

- Las casillas que una PR **añade** salen en la tarjeta marcadas como *nuevas*
  y con el número de la PR, pero no cuentan en el total ni en el progreso hasta
  que se fusiona: el trabajo sin aprobar no mueve columnas. Si la PR crea un
  fichero entero que casa con los globs (o, agrupando por sección, un `##`
  nuevo), es una tarjeta nueva en *En revisión*.
- Las **ramas sin PR** con commits en los últimos `BRANCH_LOOKBACK_DAYS` días
  (14 por defecto; 0 lo desactiva) se miran también, como mucho
  `BRANCH_LIMIT` por proyecto (10 por defecto), las más recientes. Lo que
  marcan sale como *en curso en la rama `x`*. Las ramas sin commits recientes
  no se consultan. Cada rama reciente cuesta una petición a GitHub por
  sincronización; la fecha de cada commit se pide una sola vez y se cachea.

Vale cualquier casilla de lista (`- [ ]`, `* [x]`, `1. [ ]`); las de bloques de
código se ignoran. Las tareas se agrupan por el encabezado bajo el que están.

## Puesta en marcha

```sh
cp .env.example .env      # y rellena GITHUB_TOKEN y APP_KEY
echo "APP_KEY=base64:$(openssl rand -base64 32)" >> .env   # una vez; no la cambies
mkdir -p data             # con tu usuario: si la crea Docker, es de root
docker compose up -d --build
```

La web queda en `http://127.0.0.1:8095`, solo en local a propósito: para
abrirla desde otros dispositivos, ponle delante un proxy inverso. El
`compose.yaml` trae las labels de un generador de vhosts de nginx
(`nginx.autoconf`, `nginx.domain`); si usas otro proxy, quítalas o cámbialas
por las suyas.

`APP_KEY` es obligatoria: cifra las cookies de sesión y el secreto del 2FA. Si
la cambias, el 2FA deja de funcionar y hay que volver a crear la cuenta (ver
[Si pierdes el acceso](#si-pierdes-el-acceso)).

La base de datos SQLite va a `./data`.

### Acceso: contraseña y 2FA

La web tiene **un solo usuario**, sin nombre: se entra con contraseña y un
código de 6 dígitos de una app de autenticación (Aegis, 1Password, Google
Authenticator…). Sin sesión, la API solo responde `/api/health` y `/api/auth/*`.

**Primera vez.** Al arrancar sin cuenta, el backend escribe en sus logs un
código de configuración de un solo uso:

```sh
docker compose logs backend      # busca "código de configuración"
```

Abre la web y sigue el asistente: el código de los logs → la contraseña (mínimo
12 caracteres) → escanear el QR con la app y escribir un código → guardar los
**10 códigos de recuperación**, que no se vuelven a mostrar. Sin acceso al
servidor nadie puede crear la cuenta antes que tú. Cada arranque sin cuenta
genera un código nuevo.

**Día a día.** Contraseña y código. La sesión dura 7 días de inactividad
(`SESSION_LIFETIME`, en minutos). Desde el escudo de la cabecera se ven los
códigos de recuperación que quedan y se pueden generar otros (pide un código
de la app: con una sesión abierta sola no basta); el botón de al lado cierra la
sesión. Tras 5 intentos fallidos en un minuto desde la misma IP
(contraseña, código o código de configuración), la API responde 429 hasta que
pasa el minuto. Cada intento queda registrado con IP y hora en la tabla
`login_attempts`, y el worker borra cada día los de más de 90 días
(`LOGIN_LOG_DAYS`).

**HTTPS.** La cookie de sesión es `Secure`: el navegador solo la manda por
HTTPS o a `localhost`. Si tu proxy sirve la web por HTTP, el login no se
mantendrá; sírvela por HTTPS o, solo en una red de confianza, pon
`SESSION_SECURE_COOKIE=false` en el `.env`.

**IP real detrás del proxy.** El límite de intentos va por IP, y lo que llega
al backend es la IP del proxy: si se quedara con ella, todos compartiríais
límite y cualquiera de la red podría bloquearte el login. Por eso el proxy
tiene que mandar la IP real en `X-Forwarded-For` (en nginx,
`proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;`, que los
generadores de vhosts ya ponen). `TRUSTED_PROXIES` dice de quién se acepta esa
cabecera:

| Valor | Efecto |
| --- | --- |
| `REMOTE_ADDR` (por defecto) | Solo de quien conecta a la web, que es tu proxy porque la web solo escucha en `127.0.0.1`. Se toma la última IP que añade el proxy; lo que haya escrito el cliente se ignora. |
| vacío | De nadie: todas las peticiones cuentan como la IP del proxy. |
| IPs o rangos, separados por comas | Solo de esas direcciones. |
| `*` | **No lo uses**: en Laravel significa fiarse de cualquiera, y el cliente podría inventarse la IP para saltarse el límite. |

Para comprobarlo, falla una vez la contraseña y mira la última IP registrada;
si sale una `172.x.x.x` de Docker, el proxy no manda la cabecera:

```sh
docker compose exec backend php artisan tinker --execute="echo DB::table('login_attempts')->latest('id')->value('ip');"
```

#### Si pierdes el acceso

- **Sin el móvil:** en la pantalla del código, *Usar un código de recuperación*.
  Cada uno vale una vez; luego genera otros desde el escudo de la cabecera.
- **Sin contraseña, sin móvil y sin códigos:** borra la cuenta desde el servidor.
  Los proyectos no se tocan; la web vuelve al asistente y el comando muestra el
  código de configuración nuevo (también sale en los logs al reiniciar):

  ```sh
  docker compose exec backend php artisan auth:reset
  ```

### Token de GitHub

Solo necesita **leer**, y conviene que vea únicamente los repos que quieres
seguir. Opciones:

- **Fine-grained token** (recomendado): *Settings → Developer settings →
  Fine-grained tokens*. Acceso a los repos que quieras seguir y permisos de solo
  lectura en **Contents**, **Pull requests** y **Metadata**. Cada token pertenece
  a un único propietario (tu usuario o una organización), así que solo ve los
  repos de ese propietario.
- **Classic token** con scope `repo`: ve los repos de todos los propietarios a la
  vez, pero el scope da también permiso de escritura.

**Repos de organizaciones.** Crea otro fine-grained token eligiendo la
organización en *Resource owner*, con los mismos permisos, y añádelo a
`GITHUB_TOKENS` en el `.env`:

```sh
GITHUB_TOKEN=github_pat_xxx                                    # por defecto
GITHUB_TOKENS=mi-org:github_pat_yyy,otra-org:github_pat_zzz    # uno por propietario
```

Cada repo se lee con el token de su propietario y, si no tiene, con
`GITHUB_TOKEN`. Aplica los cambios con `docker compose up -d`; si el formato no
es válido, el backend no arranca y lo dice en sus logs.

Si la organización no aparece en *Resource owner*, es que ha bloqueado este tipo
de tokens. Si exige aprobarlos, el token solo lee repos públicos hasta que lo
apruebe un administrador.

Si un token caduca, solo fallan los proyectos de su propietario, y sus repos
dejan de salir al añadir un proyecto.

### Conectar proyectos

Desde la web: **Añadir proyecto** → elige el repo, los globs de los ficheros a
leer (uno por línea) y, si quieres, una rama distinta de la principal.

**Una tarjeta por** fichero (por defecto) o por sección: con *Sección* cada
encabezado `##` con casillas es una tarjeta (`Plan/Sección`) que enlaza a su
ancla en GitHub, y
las casillas anteriores al primer `##` van a una tarjeta con el título del
fichero. Útil para planes que lo meten todo en un único `PLAN.md`. Renombrar una
sección cuenta como tarjeta nueva.

| Glob | Casa con |
| --- | --- |
| `docs/plan/*.md` | los `.md` de esa carpeta, sin subcarpetas |
| `docs/**/*.md` | los `.md` de `docs/` y todas sus subcarpetas |
| `TODO.md` | ese fichero exacto en la raíz |

El worker sincroniza todos los proyectos cada 5 minutos (`SYNC_CRON`); el botón
**Sincronizar** lo hace al momento, y el [webhook](#sincronización-al-instante-con-un-webhook-opcional)
a los pocos segundos de cada push.

La web está en castellano y en inglés: el selector **ES | EN** de la cabecera
cambia el idioma y se recuerda en el navegador.

### Sincronización al instante con un webhook (opcional)

Con un webhook de GitHub, el tablero se actualiza unos segundos después de
cada push o cambio en una PR, sin esperar a `SYNC_CRON`. La sincronización
periódica sigue funcionando por si se pierde algún aviso.

El webhook solo encola: el worker sincroniza cada 5 s lo que haya en la cola, y
varios avisos seguidos del mismo repo cuentan como uno. Se ignoran los push a
ramas que ningún proyecto sigue y las acciones de PR que no cambian el tablero
(`labeled`, `assigned`…).

1. **Secreto y ruta** en `.env`:

   ```sh
   GITHUB_WEBHOOK_SECRET=$(openssl rand -hex 32)
   # Opcional. Siempre bajo /api; pon una propia si no quieres la de por defecto.
   GITHUB_WEBHOOK_PATH=/api/webhooks/github
   ```

   Si la ruta coincide con otra de la API (por ejemplo `/api/auth/login`) o
   lleva parámetros (`{id}`), el backend no arranca y el log dice por qué.
   Sin `GITHUB_WEBHOOK_SECRET` la ruta responde 404. Toda petición tiene que
   venir firmada con ese secreto (`X-Hub-Signature-256`); si no, 401. Aplica
   con `docker compose up -d`.

2. **Publicar solo esa ruta con [Tailscale Funnel](https://tailscale.com/kb/1223/funnel).**
   Funnel publica en internet un puerto de la máquina, con todo lo que sirva
   ese puerto. Por eso va en un puerto propio (8443) y con `--set-path`
   solamente para la ruta del webhook; el resto de la app sigue sin salir de
   la tailnet:

   ```sh
   tailscale funnel --bg --https=8443 \
     --set-path /api/webhooks/github \
     http://127.0.0.1:8095/api/webhooks/github
   tailscale funnel status
   ```

   Usa la misma ruta que en `GITHUB_WEBHOOK_PATH`. Si ya entras a la app con
   `tailscale serve` en el 443, **no** actives Funnel en el 443: lo publicaría
   todo.

3. **Dar de alta el webhook en GitHub**: en el repo, *Settings → Webhooks → Add
   webhook*:
   - **Payload URL**: `https://<máquina>.<tailnet>.ts.net:8443/api/webhooks/github`
   - **Content type**: `application/json`
   - **Secret**: el valor de `GITHUB_WEBHOOK_SECRET`
   - **Events**: *Let me select individual events* → **Pushes** y **Pull requests**

   Al guardarlo, GitHub manda un `ping`; en *Recent Deliveries* tiene que salir
   `202`. Hay que darlo de alta en cada repo que sigas, o una vez en la
   organización.

### Despliegue automático (opcional)

El servidor puede actualizarse solo cuando se hace merge a `main`, sin abrir
puertos ni instalar un runner de GitHub: un timer de systemd **de usuario**
lanza `deploy/auto-deploy.sh` cada 5 minutos. Cuando hay un commit nuevo en
`origin/main` con el CI en verde, el script hace fast-forward y
`docker compose up -d --build`. Si el CI está pendiente, lo intenta en la
siguiente vuelta, y si está en rojo, no despliega. Tampoco toca nada si la
copia está en otra rama, tiene cambios sin commitear o tiene commits que no
están en `origin/main`: lo deja registrado y sale.

Viene desactivado. Para activarlo, en el servidor:

```sh
# 1. En .env
AUTO_DEPLOY=true

# 2. Instala y arranca el timer (sin sudo; AUTO_DEPLOY_INTERVAL=10min para cambiar el intervalo)
deploy/install-auto-deploy.sh

# 3. Para que el timer corra sin una sesión abierta
loginctl enable-linger "$USER"
```

Requisitos: tu usuario puede usar `docker` sin sudo, y está instalado `gh`
autenticado o, si no, `curl` y `jq` (el repo es público y la API se consulta
sin token).

```sh
systemctl --user list-timers jolo-pm-deploy.timer   # próxima ejecución
journalctl --user -u jolo-pm-deploy.service -f      # logs
systemctl --user start jolo-pm-deploy.service       # comprobar ahora
deploy/install-auto-deploy.sh uninstall             # quitarlo
```

Con `AUTO_DEPLOY` distinto de `true`, el timer sigue corriendo pero no hace
nada. Si el `compose` falla después del merge, se reintenta en cada vuelta
hasta que sale bien.

### Widget para Glance (opcional)

[Glance](https://github.com/glanceapp/glance) puede enseñar el progreso de cada
proyecto (barra con el porcentaje hecho, tareas en curso y en revisión, y hace
cuánto se sincronizó) con un widget `custom-api` que lee
`GET /api/widgets/summary`.

Esa ruta no usa la sesión de la web: pide un **token de solo lectura** propio en
la cabecera `Authorization: Bearer …`. Ese token solo abre el resumen; con él no
se puede leer ni tocar nada más de la API. Sin `WIDGET_TOKEN`, la ruta no existe
(404).

1. Genera el token y ponlo en el `.env` de jolo-PM; luego `docker compose up -d`:

   ```sh
   echo "WIDGET_TOKEN=$(openssl rand -hex 32)" >> .env
   ```

2. Pon el **mismo valor** en el entorno de Glance (`WIDGET_TOKEN=…` en su `.env`).
3. Copia [`deploy/glance/jolo-pm.yml`](deploy/glance/jolo-pm.yml) dentro de
   `widgets:` de una columna de tu `glance.yml` y cambia las direcciones de
   ejemplo: `url` es como llega Glance a jolo-PM (a través de tu proxy
   inverso) y `base-url`, como abres jolo-PM en el navegador, para los enlaces a
   cada tablero.

Para probarlo a mano:

```sh
curl -H "Authorization: Bearer $WIDGET_TOKEN" https://jolo-pm.example.lan/api/widgets/summary
```

Glance cachea la respuesta 5 minutos (`cache: 5m`), lo mismo que tarda el worker
en volver a sincronizar.

## Desarrollo

Arquitectura hexagonal en backend y frontend; ver
[`docs/architecture.md`](docs/architecture.md). El plan del propio proyecto está
en [`docs/plan/`](docs/plan/README.md) y se ve en el tablero de jolo-PM.

```sh
# Backend: Laravel 13 / PHP 8.4. Sin PHP en el host, con Docker:
cd backend
docker run --rm -u $(id -u):$(id -g) -v $PWD:/app -w /app composer:2 \
  sh -c 'composer install -q && vendor/bin/phpunit'

# Frontend: React + TypeScript + Vite. Con el stack levantado, /api se
# redirige al puerto 8095.
cd frontend
npm install
npm run dev          # http://localhost:5173
npm test && npm run typecheck
```

| Comando (en el contenedor `worker`) | Qué hace |
| --- | --- |
| `php artisan projects:sync [id]` | Sincroniza todos los proyectos, o uno |
| `php artisan projects:sync-pending` | Sincroniza lo que ha encolado el webhook (el scheduler lo lanza cada 5 s) |
| `php artisan blobs:prune` | Purga la caché de ficheros sin usar (`BLOB_TTL_DAYS`) |
| `php artisan schedule:list` | Muestra cuándo toca cada tarea |
| `php artisan auth:reset` | Borra la cuenta para volver a crearla (en el contenedor `backend`; no toca los proyectos) |
| `php artisan auth:prune-logins` | Purga el registro de inicios de sesión de más de 90 días (`LOGIN_LOG_DAYS`; el worker lo hace a diario) |
