# Integración de Pasarela de Pago (Stripe) y Billetera en PHP Puro

Aplicación desarrollada en **PHP 8.3 puro** (sin frameworks ni librerías externas) que integra la API de **Stripe** para gestionar depósitos hacia la billetera de los usuarios, recibir notificaciones de cambio de estado vía Webhooks y consultar el estado de las transacciones desde una interfaz web.

## Decisiones Técnicas y Arquitectura

* **Pasarela elegida:** Stripe (API v1) por su soporte completo de Webhooks firmados criptográficamente y consulta directa de transacciones (`PaymentIntents`).
* **PHP puro + OOP:** Comunicación con Stripe mediante `cURL` nativo y acceso a MySQL mediante `PDO` con consultas preparadas (prevención de inyección SQL).
* **Seguridad en Webhooks:** Validación manual de la firma `Stripe-Signature` usando `HMAC-SHA256`, comparación en tiempo constante (`hash_equals`) y ventana de tolerancia de 5 minutos contra ataques *replay*.
* **Idempotencia y concurrencia:** Las acreditaciones a la billetera se ejecutan dentro de una transacción SQL (`BEGIN / COMMIT`) con bloqueo de fila (`SELECT ... FOR UPDATE`) y una bandera `credited`, garantizando que un evento duplicado jamás acredite el saldo dos veces.
* **Separación pública/privada:** Apache expone únicamente `public/`, manteniendo inaccesibles `src/`, `database/` y `.env`.

## Estructura del Proyecto

```text
stripe-wallet-php/
├── docker-compose.yml          # Orquestación de PHP 8.3 + Apache y MySQL 8.0
├── Dockerfile                  # Imagen PHP con extensión pdo_mysql y DocumentRoot en /public
├── .env.example                # Plantilla de variables de entorno
├── database/
│   └── schema.sql              # Tablas users y transactions + usuario demo inicial
├── public/
│   ├── index.php               # Frontend para consultar transacciones por ID
│   └── api/
│       ├── create-payment.php  # POST: Crea un PaymentIntent de prueba y lo guarda en BD
│       ├── transaction.php     # GET: Consulta estado en Stripe y saldo en billetera local
│       └── webhook.php         # POST: Recibe y valida eventos de Stripe
└── src/
    ├── Config/
    │   └── Database.php        # Conexión PDO (Singleton)
    └── Services/
        ├── StripeService.php   # Cliente cURL para Stripe + verificación de firma HMAC
        └── WalletService.php   # Lógica transaccional e idempotente de acreditación