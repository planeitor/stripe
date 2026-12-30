# Integración de Pasarela de Pago (Stripe) y Billetera en PHP Puro

Aplicación desarrollada en **PHP 8.3 puro** (sin frameworks ni librerías externas) que integra la API de **Stripe** para gestionar depósitos hacia la billetera de los usuarios, recibir notificaciones de cambio de estado vía Webhooks y consultar el estado de las transacciones desde una interfaz web.

## Decisiones Técnicas y Arquitectura

* **Pasarela elegida:** Stripe (API v1) por su soporte completo de Webhooks firmados criptográficamente y consulta directa de transacciones (`PaymentIntents`).
* **PHP puro + arquitectura por capas:**
  * Autoloader **PSR-4** propio en `src/bootstrap.php` (sin Composer).
  * Contrato `PaymentGatewayInterface` para desacoplar la lógica de billetera de Stripe (facilita cambiar a PayPal o PayU).
  * Capa de **Repositorios** (`UserRepository`, `TransactionRepository`) que centraliza todo el SQL con `PDO` y consultas preparadas reales (`ATTR_EMULATE_PREPARES => false`).
  * Manejo centralizado de respuestas y errores mediante `JsonResponse` y `HttpException` (sin exponer detalles internos en errores `500`).
* **Seguridad en Webhooks:** Validación manual de la firma `Stripe-Signature` con `HMAC-SHA256`, comparación en tiempo constante (`hash_equals`) y ventana de tolerancia de 5 minutos contra ataques *replay*.
* **Idempotencia, concurrencia y eventos fuera de orden:**
  * Las acreditaciones se ejecutan dentro de una transacción SQL (`BEGIN / COMMIT / ROLLBACK`) con bloqueo de fila (`SELECT ... FOR UPDATE`) y la bandera `credited`.
  * Si llegan dos webhooks simultáneos para una transacción nueva, `INSERT IGNORE` + re-consulta con `FOR UPDATE` evita errores por clave duplicada y dobles acreditaciones.
  * Si un webhook tardío llega después de una acreditación (`credited = 1`), no sobrescribe el estado `succeeded`.
  * Si el usuario indicado en el webhook no existe en BD, se ignora de forma controlada (HTTP `200`) y se registra en el log para evitar reintentos infinitos.
* **Separación pública/privada:** Apache expone únicamente `public/`, protegiendo `src/`, `database/` y `.env`.

## Estructura del Proyecto

```text
stripe-wallet-php/
├── .env.example                    # Plantilla de variables de entorno
├── .gitignore                      # Excluye .env, vendor, logs y archivos de IDE
├── Dockerfile                      # Imagen PHP 8.3 + Apache con pdo_mysql y DocumentRoot en /public
├── docker-compose.yml              # Orquestación de app (PHP) y db (MySQL 8.0)
├── README.md
├── database/
│   └── schema.sql                  # Tablas users y transactions + usuario demo (id=1)
├── public/
│   ├── index.php                   # Frontend para consultar transacciones por ID
│   └── api/
│       ├── create-payment.php      # POST: Crea un PaymentIntent y lo registra en BD
│       ├── transaction.php         # GET: Consulta estado en Stripe y billetera local
│       └── webhook.php             # POST: Recibe, valida y procesa eventos de Stripe
└── src/
    ├── bootstrap.php               # Autoloader PSR-4 en PHP puro
    ├── Config/
    │   └── Database.php            # Conexión PDO (Singleton)
    ├── Contracts/
    │   ├── HttpClientInterface.php
    │   └── PaymentGatewayInterface.php
    ├── Http/
    │   ├── CurlHttpClient.php      # Cliente HTTP en cURL nativo
    │   ├── HttpException.php       # Excepción controlada con código HTTP
    │   └── JsonResponse.php        # Respuestas JSON, validación de método y errores seguros
    ├── Repositories/
    │   ├── TransactionRepository.php
    │   └── UserRepository.php
    └── Services/
        ├── StripeService.php       # Integración con Stripe + validación HMAC-SHA256
        └── WalletService.php       # Reglas de negocio, transacciones e idempotencia
└── tests/
    ├── TestCase.php                # Aserciones mínimas en PHP puro
    ├── run.php                     # Runner (--unit, --integration, --all)
    ├── Unit/
    │   ├── StripeServiceTest.php
    │   └── WalletServiceTest.php
    └── Integration/
        └── WalletIntegrationTest.php
```

## Requisitos Previos

* [Docker](https://docs.docker.com/get-docker/) y Docker Compose.
* Una cuenta de Stripe en **modo prueba (Test mode)** para obtener `STRIPE_SECRET_KEY` (`sk_test_...`).
* *(Opcional, recomendado para probar webhooks en local)* [Stripe CLI](https://stripe.com/docs/stripe-cli).

## Configuración y Ejecución

1. **Clonar el repositorio y entrar a la carpeta del proyecto:**
   ```bash
   cd stripe-wallet-php
   ```

2. **Crear el archivo `.env` a partir de la plantilla:**
   ```bash
   cp .env.example .env
   ```
   Edita `.env` y coloca tu clave de prueba de Stripe (`STRIPE_SECRET_KEY`). Si vas a usar Stripe CLI, el `STRIPE_WEBHOOK_SECRET` te lo mostrará el comando `stripe listen` del paso 4.

3. **Levantar la aplicación con Docker Compose:**
   ```bash
   docker compose up --build -d
   ```
   Esto levanta:
   * **App (Apache + PHP 8.3):** `http://localhost:8080`
   * **MySQL 8.0:** `localhost:3306` (ejecuta automáticamente `database/schema.sql` y crea el usuario demo con `id = 1`).

4. **Verificar que los contenedores estén activos:**
   ```bash
   docker compose ps
   ```

## Probar la Aplicación

### 1. Frontend de consulta
Abre `http://localhost:8080` en tu navegador e ingresa un ID de transacción de Stripe (`pi_...`) para ver su estado en tiempo real desde la API de Stripe junto con el registro y saldo de la billetera local.

### 2. Flujo manual completo en Postman (o cURL)

Para probar el ciclo completo de un depósito real en modo prueba (por ejemplo **\$5.00**), primero asegúrate de tener corriendo Stripe CLI en una terminal para que los webhooks lleguen a tu contenedor:

```bash
stripe login
stripe listen --all-snapshot --forward-to http://localhost:8080/api/webhook.php
```
*(--all-snapshot para que escuche todos los eventos)*
*(Copia el `whsec_...` que imprime la terminal en tu `.env` como `STRIPE_WEBHOOK_SECRET` y ejecuta `docker compose up -d app` si aún no lo habías configurado.)*

Luego ejecuta estos 3 pasos en orden:

#### Paso 1 — `POST` Crear el intento de depósito en tu API
* **URL:** `http://localhost:8080/api/create-payment.php`
* **Header:** `Content-Type: application/json`
* **Body (`raw` → `JSON`):**
  ```json
  {
    "amount": 5,
    "currency": "usd",
    "user_id": 1
  }
  ```
* **cURL:**
  ```bash
  curl -X POST http://localhost:8080/api/create-payment.php \
    -H "Content-Type: application/json" \
    -d '{"amount": 5, "currency": "usd", "user_id": 1}'
  ```
* **Respuesta esperada (`201 Created`):** copia el valor de `transaction_id` (`pi_...`). En este punto en Stripe aparece como `incomplete` (`requires_payment_method`) y en MySQL como `credited = 0`.

```json
{
  "message": "Intento de depósito creado correctamente.",
  "transaction_id": "pi_3XXXXXXXXXXXX",
  "status": "requires_payment_method",
  "amount": 5,
  "currency": "usd",
  "user_id": 1
}
```

#### Paso 2 — `POST` Confirmar ese mismo `PaymentIntent` en la API de Stripe
* **URL:** `https://api.stripe.com/v1/payment_intents/pi_TU_ID_AQUI/confirm`
* **Authorization:** `Bearer Token` → tu `STRIPE_SECRET_KEY` (`sk_test_...`)
* **Body (`x-www-form-urlencoded`):**
  * `payment_method`: `pm_card_visa` *(o `pm_card_chargeDeclined` para simular un pago rechazado)*
  * `return_url`: `http://localhost:8080`
* **cURL:**
  ```bash
  curl -X POST https://api.stripe.com/v1/payment_intents/pi_TU_ID_AQUI/confirm \
    -u "sk_test_TU_CLAVE:" \
    -d payment_method=pm_card_visa \
    -d return_url="http://localhost:8080"
  ```
* **Alternativa con Stripe CLI:**
  ```bash
  stripe payment_intents confirm pi_TU_ID_AQUI \
    --payment-method=pm_card_visa \
    --return-url="http://localhost:8080"
  ```
Al confirmar, Stripe cambia la transacción a `succeeded` y envía el webhook `payment_intent.succeeded` a `POST http://localhost:8080/api/webhook.php`, que acredita los **\$5.00** al usuario `#1` y marca `credited = 1`.

#### Paso 3 — `GET` Consultar el estado final y el saldo de la billetera
* **URL:** `http://localhost:8080/api/transaction.php?id=pi_TU_ID_AQUI`
* **cURL:**
  ```bash
  curl "http://localhost:8080/api/transaction.php?id=pi_TU_ID_AQUI"
  ```
También puedes ingresar `pi_TU_ID_AQUI` en el frontend (`http://localhost:8080`) y verificar que ambos paneles muestran `succeeded`, `Acreditado: Sí` y el saldo actualizado.

### 3. Probar solo el Webhook (`POST /api/webhook.php`)
Este endpoint espera el header `Stripe-Signature` y el cuerpo crudo (*raw body*) enviado por Stripe.

Si prefieres disparar un evento genérico de prueba sin crear un pago manualmente:
1. Inicia sesión y redirige eventos hacia tu contenedor:*(--all-snapshot para que escuche todos los eventos)*
   ```bash
   stripe login
   stripe listen --forward-to http://localhost:8080/api/webhook.php
   stripe listen --all-snapshot --forward-to http://localhost:8080/api/webhook.php
   ```
2. Copia el secreto `whsec_...` que imprime la terminal, pégalo en `.env` como `STRIPE_WEBHOOK_SECRET` y recrea el contenedor de la app:
   ```bash
   docker compose up -d app
   ```
3. En otra terminal, dispara un evento de pago exitoso *(esto crea un `pi_...` nuevo de prueba generado por Stripe CLI)*:
   ```bash
   stripe trigger payment_intent.succeeded
   ```
4. Verifica en `http://localhost:8080` (o en MySQL) que la transacción quedó marcada con `credited = 1` y que el saldo del usuario aumentó una sola vez incluso si reenvías el mismo evento.

## Pruebas Automatizadas (PHP Puro)

Las pruebas no requieren Composer ni librerías externas.

* **Unitarias** (sin internet ni MySQL, usan doubles en memoria):
  ```bash
  docker compose exec app php tests/run.php
  ```
* **Integración** (contra el contenedor MySQL real; crean datos temporales únicos y los eliminan al terminar):
  ```bash
  docker compose exec app php tests/run.php --integration
  ```
* **Todas juntas:**
  ```bash
  docker compose exec app php tests/run.php --all
  ```

## Verificación Rápida de Sintaxis PHP

```bash
docker compose exec app sh -c "for f in src/bootstrap.php src/*/*.php public/api/*.php; do php -l \$f; done"
```

## Detener los Servicios

```bash
docker compose down
```
*(Usa `docker compose down -v` si además deseas borrar el volumen de MySQL y empezar con la base de datos limpia.)*
