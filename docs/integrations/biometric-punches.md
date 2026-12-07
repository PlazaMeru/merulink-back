# Integración biométrico → MeruLink: recepción de marcaciones

Contrato del endpoint que usa el servicio de sincronización (instalado junto al dispositivo
biométrico) para enviar marcaciones a MeruLink. No lo usa el cliente web.

```
POST /api/integrations/biometric/v1/punches
```

## Autenticación

Cada dispositivo tiene su propio token. No usa Sanctum ni usuarios de MeruLink.

1. Registrar el dispositivo (una sola vez, **dentro del contenedor** del backend; en el host
   de Windows no hay PostgreSQL escuchando y el comando falla con *connection refused*):

   ```bash
   # Producción (BD merulink, servicio .NET apuntando a localhost:8082)
   docker exec merulink-demo-backend-1 php artisan attendance:device-create "Entrada personal" --model="FacePass 7 Pro" --location="Recepción"

   # Desarrollo (BD merulink_dev, servicio .NET apuntando a localhost:8083)
   docker exec merulink-demo-dev-backend-1 php artisan attendance:device-create "Entrada personal" --model="FacePass 7 Pro" --location="Recepción"
   ```

   El comando muestra el token **una sola vez**. En base de datos solo se guarda su hash SHA-256.
2. Configurar ese token en el servicio de sincronización y enviarlo en cada request:

   ```
   Authorization: Bearer <token>
   Accept: application/json
   Content-Type: application/json
   ```

3. Para revocarlo, desactivar el dispositivo (`biometric_devices.status = false`).

## Request

| Campo | Tipo | Obligatorio | Descripción |
|---|---|---|---|
| `punches` | array | sí | Lote de 1 a 1000 marcaciones |
| `punches[].device_user_id` | string o entero | sí | ID del usuario en el dispositivo (máx. 50). Se vincula con `employees.biometric_id` |
| `punches[].punched_at` | string | sí | Fecha y hora local del dispositivo, ISO 8601 sin zona horaria: `2026-11-20T07:58:12` |
| `punches[].verify_method` | string | no | Método reportado por el dispositivo (máx. 30), p. ej. `face`, `fingerprint`, `card`, `password` |
| `punches[].record_type` | entero | no | Código de estado de asistencia crudo del dispositivo (0–65535) |

```json
{
  "punches": [
    { "device_user_id": "1001", "punched_at": "2026-11-20T07:58:12", "verify_method": "face", "record_type": 0 },
    { "device_user_id": "1002", "punched_at": "2026-11-20T08:03:40", "verify_method": "face" }
  ]
}
```

## Respuestas

**200: lote recibido**

```json
{
  "status": "ok",
  "code": "stored_attendance_punches",
  "message": "Marcaciones recibidas correctamente",
  "timestamp": "2026-11-20T08:05:00.000000Z",
  "data": { "received": 2, "inserted": 2, "duplicates": 0 }
}
```

| Código | Cuándo | Qué debe hacer el servicio |
|---|---|---|
| 200 | Lote procesado | Marcar el lote como enviado |
| 401 | Token ausente, inválido o dispositivo desactivado | No reintentar; revisar la configuración del token |
| 422 | Formato inválido (fecha, lote vacío, más de 1000, etc.) | No reintentar el mismo lote; registrar el error. Respuesta estándar de Laravel: `{ "message", "errors" }` |
| 429 | Más de 60 requests por minuto | Esperar los segundos de la cabecera `Retry-After` y reintentar |
| 5xx / sin conexión | MeruLink no disponible | Conservar el lote en cola local y reintentar con espera creciente |

## Comportamiento

- **Idempotente:** una marcación se identifica por dispositivo + `device_user_id` + `punched_at`.
  Reenviar un lote ya enviado no crea duplicados (se cuentan en `duplicates`), así que el servicio
  puede reintentar sin riesgo.
- **IDs sin empleado:** si `device_user_id` no coincide con ningún `employees.biometric_id`,
  la marcación se guarda igual, sin empleado vinculado.
- **Hora local:** `punched_at` se guarda tal como lo reporta el dispositivo, sin conversión de zona horaria.
- Cada lote procesado actualiza `biometric_devices.last_seen_at` (último contacto del servicio).
  `last_sync_at` lo actualiza solo el heartbeat (ver abajo).

## Heartbeat y sincronización bajo demanda

```
POST /api/integrations/biometric/v1/heartbeat
```

MeruLink nunca se conecta al equipo del hotel: el servicio de sincronización envía un heartbeat
periódico (p. ej. cada 15 s) y en la respuesta recibe si alguien pidió "Sincronizar ahora" desde la web.
Misma autenticación (token del dispositivo) y mismo límite de 60 requests por minuto, compartido con
el endpoint de marcaciones.

| Campo | Tipo | Obligatorio | Descripción |
|---|---|---|---|
| `device_connected` | booleano | sí | Si el servicio alcanza el dispositivo biométrico en este momento (informativo) |
| `sync_completed` | booleano | sí | `true` cuando terminó una descarga completa del dispositivo desde el heartbeat anterior y la cola local quedó vacía |

```json
{ "device_connected": true, "sync_completed": false }
```

**200: heartbeat recibido**

```json
{
  "status": "ok",
  "code": "received_biometric_heartbeat",
  "message": "Latido recibido correctamente",
  "timestamp": "2026-11-22T12:00:00+00:00",
  "data": { "sync_requested": true }
}
```

Errores: 401, 422 y 429 igual que en el endpoint de marcaciones.

- `last_seen_at`: se actualiza en cada heartbeat y en cada lote de marcaciones. Indica que el
  servicio está vivo, no que los datos estén al día.
- `last_sync_at`: se actualiza solo cuando el heartbeat trae `sync_completed: true`. Es la
  "última sincronización" que muestra la web.
- `sync_requested`: si había una solicitud pendiente se responde `true` y la solicitud se borra
  en la misma operación, así que se entrega **una sola vez** (dos heartbeats simultáneos no la
  reciben ambos). Al recibir `true`, el servicio debe descargar el dispositivo de inmediato, enviar
  las marcaciones y reportar `sync_completed: true` en el siguiente heartbeat. Si el servicio no
  hace nada con ella, la web no verá avanzar `last_sync_at`.

## Versionado

Los cambios compatibles (campos opcionales nuevos) se agregan en `v1`. Un cambio incompatible
se publica como `v2` y `v1` se mantiene hasta que el servicio instalado se actualice.
