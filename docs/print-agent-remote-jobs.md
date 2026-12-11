# Contrato Laravel ↔ print-agent: trabajos de impresión remotos

Destinatario: quien implemente el modo remoto en el repositorio `print-agent`.
Lado Laravel: `system-manager-ferreteria` (implementado y con tests en
`tests/Feature/RemotePrintJobsTest.php`).

## 1. Modelo de integración

La etiquetadora (SCH-TEC 410B, USB, etiquetas de 50 × 30 mm a 203 dpi) está
conectada a **otra PC con Windows**, no a la PC donde se usa el navegador. Por eso
no sirve el flujo actual del navegador (`fetch` a `127.0.0.1:58432`). El flujo nuevo es
**pull**:

```
Usuario (panel)          Laravel (nube)                     print-agent (PC Windows)
  "Imprimir etiqueta" ─▶ genera ZPL, guarda print_jobs
                         status = pending
                                             ◀── POST /jobs/claim  (cada N segundos)
                         pending → processing ──▶ 200 + trabajo
                                                    envía "content" RAW a la impresora
                                                    mapeada para "destination"
                                             ◀── POST /jobs/{id}/complete  (o /fail)
                         processing → completed
  notificación ◀──────── (o failed + error_message)
```

- Laravel **solo conoce destinos lógicos** (`product_labels`). El nombre de la
  impresora de Windows se configura únicamente en el print-agent.
- La PC del agente no necesita puertos abiertos: solo hace salidas HTTPS hacia
  `APP_URL`.
- No se agregó heartbeat: el proyecto no tiene estado online del agente (ver §8).

## 2. Autenticación y headers

| Header | Valor | Obligatorio |
|---|---|---|
| `Authorization` | `Bearer <PRINT_AGENT_TOKEN>` | Sí |
| `Accept` | `application/json` | Recomendado (la API responde JSON igual) |
| `Content-Type` | `application/json` | Sí en los `POST` con cuerpo |

- El token es un secreto compartido. En Laravel está en `PRINT_AGENT_TOKEN`, con un mínimo
  de 32 caracteres, y se compara en tiempo constante. En el agente debe vivir en su `config\.env`,
  nunca en el código.
- Siempre por HTTPS (`APP_URL` de producción).
- Límite de 120 requests por minuto por IP. Si se supera, se recibe `429`
  con `Retry-After`.

Respuestas de autenticación:

| Código | Cuándo | Qué hace el agente |
|---|---|---|
| `401` | Token ausente o incorrecto (`WWW-Authenticate: Bearer`) | Loguear y reintentar con backoff largo (≥ 60 s) |
| `503` | Token no configurado en Laravel o `PRINT_AGENT_REMOTE_ENABLED=false` | Ídem |

## 3. Endpoints

Base: `{APP_URL}/api/print-agent`. Todos los cuerpos y respuestas son JSON, y las
fechas van en ISO 8601 con zona horaria.

### 3.1 Reclamar el próximo trabajo: `POST /jobs/claim`

Toma el trabajo **pending más antiguo** del destino y lo pasa a
**processing** en una sola operación atómica. Reclamar y marcar como `processing` es el
mismo paso: así no queda una ventana en la que dos agentes tomen el mismo trabajo.

Request:

```json
{
  "destination": "product_labels",
  "request_id": "3f1c2a9e-7b4d-4c1e-9a7f-2d6b8e0c5a11"
}
```

- `destination`: obligatorio, `[A-Za-z0-9_.-]`, máx. 64.
- `request_id`: obligatorio, UUID generado por el agente **para este reclamo**. Es
  la clave de idempotencia: si el agente reintenta con el mismo `request_id`
  (porque se cortó la red y no le llegó la respuesta), recibe **el mismo trabajo**,
  no otro. Si se reintenta con un `request_id` nuevo, se toma el siguiente trabajo
  pendiente y el anterior queda en `processing`, sin imprimir.

Respuestas:

`200 OK`: hay un trabajo para imprimir (respuesta real):

```json
{
  "data": {
    "id": "01a25d8e-1bd7-72db-b33b-b57653e745dc",
    "destination": "product_labels",
    "type": "product_label",
    "format": "zpl",
    "copies": 2,
    "description": "Martillo galponero 500 g",
    "media": { "dpi": 203, "width_mm": 50, "height_mm": 30, "width_dots": 400, "height_dots": 240 },
    "status": "processing",
    "error_message": null,
    "created_at": "2026-12-09T22:25:24-03:00",
    "claimed_at": "2026-12-09T22:25:24-03:00",
    "completed_at": null,
    "failed_at": null,
    "content": "^XA\n^CI0\n^PW400\n^LL240\n^LH0,0\n^FO16,10^A0N,24,20^FB368,1,0,C^FH^FDMartillo galponero 500 g^FS\n^FO16,64^A0N,44,40^FB368,1,0,C^FH^FD$ 12.345,00^FS\n^BY2,2,86\n^FO22,114^BCN,86,N,N,N^FD7791234567893^FS\n^FO16,204^A0N,20,20^FB368,1,0,C^FH^FD7791234567893^FS\n^PQ2\n^XZ\n"
  }
}
```

`204 No Content`: no hay trabajos pendientes para ese destino (sin cuerpo).

`409 Conflict`: ese `request_id` ya se usó para un trabajo de **otro** destino.

`422 Unprocessable Entity`: faltan campos o el formato es inválido.

> Si un reclamo repetido (mismo `request_id`) devuelve un trabajo con `status` distinto de
> `processing` (`completed` o `failed`), ese trabajo ya se cerró: **no se imprime**.

### 3.2 Consultar un trabajo: `GET /jobs/{id}`

Devuelve el trabajo (incluido `content`) con el mismo formato que el `200` de §3.1.
Sirve para conciliar el estado local del agente después de un corte. `404` si no
existe.

### 3.3 Confirmar impresión: `POST /jobs/{id}/complete`

Sin cuerpo. Pasa `processing → completed`. **Idempotente**: repetirlo devuelve
`200` con el estado actual, sin cambios ni avisos duplicados al usuario.

`200 OK` (respuesta real; las confirmaciones no incluyen `content`):

```json
{
  "data": {
    "id": "01a25d8e-1bd7-72db-b33b-b57653e745dc",
    "destination": "product_labels",
    "type": "product_label",
    "format": "zpl",
    "copies": 2,
    "description": "Martillo galponero 500 g",
    "media": { "dpi": 203, "width_mm": 50, "height_mm": 30, "width_dots": 400, "height_dots": 240 },
    "status": "completed",
    "error_message": null,
    "created_at": "2026-12-09T22:25:24-03:00",
    "claimed_at": "2026-12-09T22:25:24-03:00",
    "completed_at": "2026-12-09T22:25:24-03:00",
    "failed_at": null
  }
}
```

### 3.4 Informar error: `POST /jobs/{id}/fail`

```json
{ "error": "La impresora no responde (USB desconectado)" }
```

- `error`: obligatorio, texto de hasta 2000 caracteres. Se guarda en `error_message` y se
  le muestra al usuario.
- Pasa `processing → failed`. **Idempotente**: repetirlo devuelve `200` y conserva
  el primer error.

### 3.5 Conflictos (`409`) en complete y fail

Se reciben cuando la transición no es válida: el trabajo nunca fue reclamado
(`pending`), se confirma como impreso un trabajo ya informado como fallido, o al revés. El
cuerpo incluye el estado actual (respuesta real):

```json
{
  "message": "El trabajo ya fue confirmado como impreso.",
  "data": { "id": "01a25d8e-…", "status": "completed", "…": "…" }
}
```

El agente loguea el conflicto y **no** vuelve a imprimir.

### 3.6 Otros errores

- `404` con `{"message": "..."}`: el `id` no existe.
- `422` con `{"message": "...", "errors": {"campo": ["..."]}}`: los mensajes pueden venir en
  inglés. El agente debe guiarse por el código HTTP, no por el texto.
- `5xx`: error del servidor. El agente reintenta la **misma** llamada con backoff.

## 4. Estados

```
pending ──claim──▶ processing ──complete──▶ completed
                        └───────fail──────▶ failed
```

- No hay otras transiciones. En particular, **`processing` nunca vuelve solo a
  `pending`**: si el agente se cae después de reclamar y no confirma, el trabajo queda
  en `processing` y se ve así en el panel ("Cola de impresión"). Lo vuelve a
  imprimir una persona. Esto evita impresiones duplicadas a cambio de que un trabajo
  pueda quedar sin imprimir.

## 5. Formato exacto del payload de impresión

- `format`: `"zpl"` (ZPL II). Es lo único que genera Laravel por ahora.
- `content`: uno o más bloques `^XA … ^XZ` separados por `\n`. Un trabajo de
  "Imprimir etiquetas" sobre varios productos trae un bloque por producto.
- **Las copias ya están dentro del ZPL** (`^PQ<n>` en cada bloque). El campo
  `copies` es solo informativo: el agente envía `content` **una sola vez**, sin
  repetirlo.
- Solo contiene ASCII imprimible (0x20 a 0x7E) y `\n`. Enviarlo en modo RAW tal
  cual: el `ZebraDriver` actual (`content.encode("utf-8")`, `send_raw_bytes`) ya
  sirve sin cambios.
- No modificar, validar ni reinterpretar el ZPL: el agente no tiene lógica de negocio.
- Medidas: `^PW400` × `^LL240` puntos = 50 × 30 mm a 203 dpi (`media` repite esos
  valores para logs y diagnóstico).
- Detalles del ZPL:
  - Contenido: nombre del producto (hasta 3 líneas), código de barras y el código
    en texto. **Sin precio** (pedido del cliente, 2026-12-11).
  - `^CI0`: los textos se transliteran a ASCII (á→a, ñ→n). Los caracteres `^`, `~`
    y `_` de los nombres llegan escapados con `^FH` (`_5E`, `_7E`, `_5F`).
  - Código de barras Code 128 (`^BC`, subconjunto B, sin códigos de invocación)
    con el texto del código impreso debajo como campo aparte.
  - El ZPL **no** envía `^MN`, `^MT`, `^MD` ni velocidad: el tipo de medio (etiqueta con
    gap), la oscuridad y la calibración se configuran en la impresora.

Ejemplo de etiqueta de un producto con 2 copias:

```
^XA
^CI0
^PW400
^LL240
^LH0,0
^FO16,36^A0N,24,20^FB368,1,0,C^FH^FDMartillo galponero 500 g^FS
^BY2,2,104
^FO22,96^BCN,104,N,N,N^FD7791234567893^FS
^FO16,204^A0N,20,20^FB368,1,0,C^FH^FD7791234567893^FS
^PQ2
^XZ
```

Requisitos de la impresora: la SCH-TEC 410B debe estar en **emulación ZPL** (si
autodetecta el lenguaje, no hace falta tocar nada) y calibrada para etiquetas de
50 × 30 mm con gap.

## 6. Comportamiento esperado del print-agent

1. **Configuración** (en su `config\.env`, no en Laravel):
   - URL base de Laravel (`APP_URL`) y el mismo `PRINT_AGENT_TOKEN`.
   - Mapa de destino lógico a impresora de Windows, por ejemplo
     `{"product_labels": "<nombre exacto de la impresora instalada>"}`.
   - Intervalo de consulta: 2 a 5 s recomendado. Con un solo destino, 3 s son unos
     20 req/min, lejos del límite de 120.
2. Solo reclama los destinos que tiene mapeados.
3. **Ciclo por destino**:
   1. Genera un `request_id` (UUID v4) y lo **persiste** antes de enviarlo.
   2. `POST /jobs/claim`. Ante un error de red, `5xx` o `429`, reintenta **con el mismo
      `request_id`** hasta obtener una respuesta definitiva.
   3. `204`: descarta el `request_id` y espera el intervalo.
   4. `200` con `status = processing`: persiste "recibido {id}", envía `content` RAW
      una vez a la impresora mapeada y persiste "enviado {id}".
   5. Si se envió bien: `POST /jobs/{id}/complete`. Si hubo error:
      `POST /jobs/{id}/fail` con el mensaje. En ambos casos, ante un error de red o un `5xx`,
      reintenta la misma llamada; con `200` o `409` termina.
   6. Descarta el `request_id` y vuelve al paso 1.
4. **Recuperación tras reinicio** (según lo persistido):
   - Reclamo sin respuesta: repetir el `claim` con el mismo `request_id`.
   - "Recibido" pero no "enviado": `GET /jobs/{id}`. Si sigue en `processing`,
     imprimir y confirmar.
   - "Enviado" sin confirmar: **no reimprimir**. Enviar `complete`.
   - Si no se sabe si llegó a la impresora: enviar `fail` con un mensaje claro (por ejemplo
     "El agente se reinició durante la impresión; verificar si salió la
     etiqueta"). Decide la persona.
5. Nunca imprimir un trabajo cuyo `status` no sea `processing`.
6. `401`/`503`: loguear y esperar ≥ 60 s. No insistir en bucle.
7. Procesar los trabajos de un destino de a uno y en orden (el `claim` ya
   devuelve el más antiguo).

## 7. Variables de entorno de Laravel

| Variable | Default | Descripción |
|---|---|---|
| `PRINT_AGENT_REMOTE_ENABLED` | `false` | Activa la cola remota. Con `false`, "Imprimir etiqueta" usa el flujo anterior (ESC/POS por navegador a la impresora de tickets) y la API responde `503`. |
| `PRINT_AGENT_TOKEN` | — | Secreto compartido con el agente (≥ 32 caracteres). Generarlo con `openssl rand -hex 32`. |
| `PRINT_AGENT_LABEL_DESTINATION` | `product_labels` | Destino lógico de las etiquetas de producto. |
| `PRINT_AGENT_LABEL_WIDTH_MM` | `50` | Ancho de la etiqueta. |
| `PRINT_AGENT_LABEL_HEIGHT_MM` | `30` | Alto de la etiqueta. |
| `PRINT_AGENT_LABEL_DPI` | `203` | Resolución del cabezal. |
| `PRINT_AGENT_LABEL_DEFAULT_COPIES` | `1` | Copias sugeridas en el formulario. |
| `PRINT_AGENT_LABEL_MAX_COPIES` | `100` | Máximo de copias por producto (se valida en el formulario y en el servicio). |

Después de cambiarlas en producción: `php artisan config:clear` (o `config:cache`).

## 8. Fuera de alcance / pendientes

- **Heartbeat / estado online del agente**: no existe en el proyecto, así que no se
  agregó. Si se necesita, el lugar natural es `POST /api/print-agent/heartbeat`
  con el mismo token.
- No hay expiración automática de trabajos viejos: si el agente estuvo apagado,
  al volver imprime lo que quedó en `pending`.
- Ejemplo con curl:

```bash
curl -sS -X POST "$APP_URL/api/print-agent/jobs/claim" \
  -H "Authorization: Bearer $PRINT_AGENT_TOKEN" \
  -H "Accept: application/json" -H "Content-Type: application/json" \
  -d '{"destination":"product_labels","request_id":"'"$(uuidgen)"'"}'
```
