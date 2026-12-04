# Flexi Events Queue

Módulo opcional que ofrece una cola JSON local, privada por instalación Flexi, y el comando `events:work`. Solo los listeners declarados en `async_listeners` se encolan. Los listeners de `listeners` siguen ejecutándose dentro del flujo actual.

## Activación

```bash
php bin/console -c modules:activate module_name=EventsQueue
php bin/console -c container:compile
```

Configura listeners bajo `async_listeners` en cualquier `listeners.json`. Usa `FLEXI_EVENT_QUEUE_PATH` para seleccionar un directorio persistente distinto de `var/events/queue`. El directorio debe permitir lectura y escritura al usuario del proceso web y del worker, sin ser accesible públicamente.

## Ejecutar

```bash
# Procesar como máximo un trabajo y salir
php bin/console -c events:work once=true

# Worker persistente; administrarlo con systemd o Supervisor
php bin/console -c events:work sleep=1

# Procesar hasta 100 trabajos y salir
php bin/console -c events:work once=false max_jobs=100
```

La cola entrega al menos una vez. Los listeners pueden ejecutarse de nuevo tras una caída y deben ser idempotentes. Tras cinco fallos, el mensaje se mueve a `failed/`. Los listeners reciben `Flexi\Contracts\Classes\QueuedEvent`, un `EventInterface` genérico reconstruido desde JSON; por tanto, usa datos serializables y evita depender de una clase de evento concreta.

Consulta la guía `docs/async-event-queue.md` del repositorio `flexi-core` para el modelo de entrega, operación y supervisión.
