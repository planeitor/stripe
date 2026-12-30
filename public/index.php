<?php
declare(strict_types=1);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Consulta de Transacciones - Stripe Wallet</title>
    <style>
        :root {
            --bg: #f4f6f9;
            --card: #ffffff;
            --text: #1e293b;
            --muted: #64748b;
            --primary: #635bff;
            --primary-hover: #4f46e5;
            --border: #e2e8f0;
            --success-bg: #dcfce7;
            --success-text: #166534;
            --warn-bg: #fef3c7;
            --warn-text: #92400e;
            --error-bg: #fee2e2;
            --error-text: #991b1b;
        }

        * { box-sizing: border-box; }

        body {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            background: var(--bg);
            color: var(--text);
            margin: 0;
            padding: 2rem 1rem;
            display: flex;
            justify-content: center;
        }

        .container {
            width: 100%;
            max-width: 680px;
        }

        .card {
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 12px;
            padding: 1.75rem;
            box-shadow: 0 4px 12px rgba(15, 23, 42, 0.05);
            margin-bottom: 1.25rem;
        }

        h1 {
            margin: 0 0 0.4rem;
            font-size: 1.4rem;
        }

        .subtitle {
            margin: 0 0 1.5rem;
            color: var(--muted);
            font-size: 0.92rem;
        }

        form {
            display: flex;
            gap: 0.75rem;
        }

        input[type="text"] {
            flex: 1;
            padding: 0.7rem 0.9rem;
            border: 1px solid var(--border);
            border-radius: 8px;
            font-size: 0.95rem;
            font-family: monospace;
        }

        input[type="text"]:focus {
            outline: 2px solid var(--primary);
            border-color: transparent;
        }

        button {
            background: var(--primary);
            color: #fff;
            border: none;
            border-radius: 8px;
            padding: 0.7rem 1.25rem;
            font-size: 0.95rem;
            font-weight: 600;
            cursor: pointer;
            transition: background 0.15s ease;
        }

        button:hover { background: var(--primary-hover); }
        button:disabled { opacity: 0.6; cursor: not-allowed; }

        .alert {
            padding: 0.9rem 1rem;
            border-radius: 8px;
            font-size: 0.92rem;
            margin-top: 1rem;
            display: none;
        }

        .alert.error {
            background: var(--error-bg);
            color: var(--error-text);
            display: block;
        }

        .results {
            display: none;
        }

        .grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(260px, 1fr));
            gap: 1rem;
        }

        .panel {
            border: 1px solid var(--border);
            border-radius: 10px;
            padding: 1.1rem;
            background: #f8fafc;
        }

        .panel h2 {
            margin: 0 0 0.9rem;
            font-size: 1rem;
            border-bottom: 1px solid var(--border);
            padding-bottom: 0.5rem;
        }

        .row {
            display: flex;
            justify-content: space-between;
            padding: 0.4rem 0;
            font-size: 0.9rem;
            gap: 0.5rem;
        }

        .label { color: var(--muted); }
        .value { font-weight: 600; text-align: right; word-break: break-word; }

        .badge {
            display: inline-block;
            padding: 0.15rem 0.55rem;
            border-radius: 999px;
            font-size: 0.8rem;
            font-weight: 700;
            text-transform: uppercase;
        }

        .badge-success { background: var(--success-bg); color: var(--success-text); }
        .badge-warn    { background: var(--warn-bg);    color: var(--warn-text); }
        .badge-error   { background: var(--error-bg);   color: var(--error-text); }

        .tx-header {
            font-size: 0.85rem;
            color: var(--muted);
            margin-bottom: 1rem;
            font-family: monospace;
        }

        .empty-local {
            color: var(--muted);
            font-size: 0.88rem;
            margin: 0;
        }
    </style>
</head>
<body>
    <main class="container">
        <section class="card">
            <h1>Consulta de Transacciones</h1>
            <p class="subtitle">Ingresa el ID de la transacción de Stripe (<code>pi_...</code>) para consultar su estado en tiempo real y en la billetera local.</p>

            <form id="lookup-form">
                <input
                    type="text"
                    id="transaction-id"
                    name="id"
                    placeholder="Ej: pi_3Us4VzJUX4EC8OP505mjJq5C"
                    autocomplete="off"
                    required
                >
                <button type="submit" id="submit-btn">Consultar</button>
            </form>

            <div id="error-box" class="alert" role="alert"></div>
        </section>

        <section id="results" class="card results" aria-live="polite">
            <div class="tx-header">ID: <strong id="res-tx-id"></strong></div>

            <div class="grid">
                <!-- Panel Stripe -->
                <div class="panel">
                    <h2>Estado en Stripe (API)</h2>
                    <div class="row">
                        <span class="label">Estado</span>
                        <span class="value"><span id="stripe-status" class="badge"></span></span>
                    </div>
                    <div class="row">
                        <span class="label">Monto</span>
                        <span class="value" id="stripe-amount"></span>
                    </div>
                    <div class="row">
                        <span class="label">Fecha creación</span>
                        <span class="value" id="stripe-created"></span>
                    </div>
                </div>

                <!-- Panel Billetera Local -->
                <div class="panel">
                    <h2>Billetera Local (MySQL)</h2>
                    <div id="local-details">
                        <div class="row">
                            <span class="label">Estado local</span>
                            <span class="value" id="local-status"></span>
                        </div>
                        <div class="row">
                            <span class="label">Acreditado</span>
                            <span class="value"><span id="local-credited" class="badge"></span></span>
                        </div>
                        <div class="row">
                            <span class="label">Usuario</span>
                            <span class="value" id="local-user"></span>
                        </div>
                        <div class="row">
                            <span class="label">Saldo actual</span>
                            <span class="value" id="local-balance"></span>
                        </div>
                    </div>
                    <p id="local-empty" class="empty-local" style="display: none;">
                        Esta transacción existe en Stripe, pero aún no está registrada en la base de datos local.
                    </p>
                </div>
            </div>
        </section>
    </main>

    <script>
        const form = document.getElementById('lookup-form');
        const input = document.getElementById('transaction-id');
        const submitBtn = document.getElementById('submit-btn');
        const errorBox = document.getElementById('error-box');
        const resultsSection = document.getElementById('results');

        function setBadge(element, text, statusType) {
            element.textContent = text;
            element.className = 'badge';
            if (statusType === 'success') {
                element.classList.add('badge-success');
            } else if (statusType === 'error') {
                element.classList.add('badge-error');
            } else {
                element.classList.add('badge-warn');
            }
        }

        function mapStripeStatusType(status) {
            if (status === 'succeeded') return 'success';
            if (status === 'canceled' || status === 'payment_failed') return 'error';
            return 'warn';
        }

        form.addEventListener('submit', async (event) => {
            event.preventDefault();

            const txId = input.value.trim();
            if (!txId) return;

            errorBox.className = 'alert';
            errorBox.textContent = '';
            resultsSection.style.display = 'none';
            submitBtn.disabled = true;
            submitBtn.textContent = 'Consultando...';

            try {
                const response = await fetch(`/api/transaction.php?id=${encodeURIComponent(txId)}`);
                const data = await response.json();

                if (!response.ok) {
                    throw new Error(data.error || 'No se pudo consultar la transacción.');
                }

                document.getElementById('res-tx-id').textContent = data.transaction_id;
                setBadge(
                    document.getElementById('stripe-status'),
                    data.stripe.status,
                    mapStripeStatusType(data.stripe.status)
                );
                document.getElementById('stripe-amount').textContent =
                    `${Number(data.stripe.amount).toFixed(2)} ${data.stripe.currency}`;
                document.getElementById('stripe-created').textContent = data.stripe.created;

                const localDetails = document.getElementById('local-details');
                const localEmpty = document.getElementById('local-empty');

                if (data.local) {
                    localDetails.style.display = 'block';
                    localEmpty.style.display = 'none';

                    document.getElementById('local-status').textContent = data.local.status;
                    setBadge(
                        document.getElementById('local-credited'),
                        data.local.credited ? 'Sí' : 'No',
                        data.local.credited ? 'success' : 'warn'
                    );
                    document.getElementById('local-user').textContent =
                        `${data.local.user_name} (#${data.local.user_id})`;
                    document.getElementById('local-balance').textContent =
                        `$${Number(data.local.wallet_balance).toFixed(2)}`;
                } else {
                    localDetails.style.display = 'none';
                    localEmpty.style.display = 'block';
                }

                resultsSection.style.display = 'block';
            } catch (err) {
                errorBox.textContent = err.message;
                errorBox.className = 'alert error';
            } finally {
                submitBtn.disabled = false;
                submitBtn.textContent = 'Consultar';
            }
        });
    </script>
</body>
</html>