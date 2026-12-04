<?php
/**
 * Configuração da ligação à base de dados.
 * Valores por defeito do XAMPP: utilizador "root" sem password.
 */

define('DB_HOST', 'localhost');
define('DB_NAME', 'trustport');
define('DB_USER', 'root');
define('DB_PASS', '');
define('DB_CHARSET', 'utf8mb4');

// ------------------------------------------------------------------
// WP1: pagamentos com o MockGateway (gateway "Trustport", template Stripe)
// A chave secreta só existe aqui, no servidor: nunca é enviada para o browser.
// ------------------------------------------------------------------
define('MOCKGATEWAY_URL', 'https://mockgateway.com/api/base/stripe-bn4mbj');
define('MOCKGATEWAY_KEY', '');
define('MOCKGATEWAY_CURRENCY', 'eur');