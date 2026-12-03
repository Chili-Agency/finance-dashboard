<?php
declare(strict_types=1);

/*
 * Autenticação do dashboard.
 *
 * Os usuários vivem na tabela `dashboard_users` (ver sql/001_dashboard_users.sql).
 * A senha nunca é guardada em texto: só o hash gerado por password_hash().
 * Para gerar um hash: php bin/hash-password.php
 */

const AUTH_SESSION_NAME = 'chili_finance_session';
const AUTH_IDLE_SECONDS = 8 * 60 * 60;
const AUTH_MAX_ATTEMPTS = 5;
const AUTH_LOCK_SECONDS = 5 * 60;

/* Origens que podem embutir o dashboard em <iframe> (CSP frame-ancestors). */
const AUTH_FRAME_ANCESTORS = ['https://app.clickup.com', 'https://*.clickup.com'];

/*
 * Perfis (coluna role de dashboard_users, ver sql/006_user_roles.sql) e o que cada um pode gravar.
 * Todos os perfis veem todas as páginas; a diferença está nos dados que podem inserir.
 *   manual_inputs: Target MRR, COGS e margem, outros custos de aquisição, juros de atraso,
 *                  importação da planilha de metas.
 *   sales_targets: meta de vendas da página Sales.
 *   kpi_scorecard: ver a página KPI scorecard (todos os perfis).
 *   kpi_scorecard_edit: usar os campos e botões da página KPI scorecard (salvar, enviar ao ClickUp, apagar). Só admin e kpi.
 * O perfil kpi só mexe na página KPI scorecard; nas demais páginas só visualiza.
 * Perfil com lista vazia só visualiza. Perfil que não está aqui também não grava nada.
 */
const AUTH_ROLES = [
    'admin' => ['manual_inputs', 'sales_targets', 'cogs_sheet', 'account_map', 'kpi_scorecard', 'kpi_scorecard_edit'],
    'sales' => ['sales_targets', 'kpi_scorecard'],
    'ppc' => ['kpi_scorecard'],
    'seo' => ['kpi_scorecard'],
    // Soma de seo + ppc: só visualiza (nada de manual_inputs, sales_targets nem cogs_sheet).
    'account_manager' => ['account_map', 'kpi_scorecard'],
    // Só mexe na página KPI scorecard (campos, salvar, enviar ao ClickUp, apagar). O resto do dashboard é só visualização.
    'kpi' => ['kpi_scorecard', 'kpi_scorecard_edit'],
];

function auth_start(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

    // Permite o embed (ClickUp) e bloqueia qualquer outra origem.
    header('Content-Security-Policy: frame-ancestors \'self\' ' . implode(' ', AUTH_FRAME_ANCESTORS));

    session_name(AUTH_SESSION_NAME);
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $https,
        'httponly' => true,
        // Em iframe de outro site o cookie só é enviado com SameSite=None (exige HTTPS).
        'samesite' => $https ? 'None' : 'Lax',
    ]);
    ini_set('session.use_strict_mode', '1');
    session_start();
}

function auth_db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $config = require __DIR__ . '/config.php';
    $db = $config['db'];
    $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $db['host'], $db['port'] ?? 3306, $db['name']);

    $pdo = new PDO($dsn, $db['user'], $db['pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    return $pdo;
}

/** @return array{id:int,email:string,name:string,password_hash:string,role:string}|null */
function auth_find_user(string $email): ?array
{
    $email = strtolower(trim($email));
    if ($email === '') {
        return null;
    }
    try {
        $select = auth_db()->prepare(
            'SELECT id, email, name, password_hash, role
               FROM dashboard_users
              WHERE email = ? AND is_active = 1
              LIMIT 1'
        );
        $select->execute([$email]);
    } catch (PDOException $error) {
        // Banco ainda sem a coluna role (sql/006_user_roles.sql não rodou): todos são admin, como antes.
        if (($error->errorInfo[1] ?? null) !== 1054) {
            throw $error;
        }
        $select = auth_db()->prepare(
            "SELECT id, email, name, password_hash, 'admin' AS role
               FROM dashboard_users
              WHERE email = ? AND is_active = 1
              LIMIT 1"
        );
        $select->execute([$email]);
    }
    $row = $select->fetch();
    if (!is_array($row)) {
        return null;
    }
    $row['id'] = (int) $row['id'];
    return $row;
}

function auth_verify_password(?array $user, string $password): bool
{
    if ($user === null) {
        password_hash($password, PASSWORD_DEFAULT);
        return false;
    }
    return password_verify($password, $user['password_hash']);
}

function auth_after_login(array $user, string $password): void
{
    try {
        $pdo = auth_db();
        if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
            $pdo->prepare('UPDATE dashboard_users SET password_hash = ? WHERE id = ?')
                ->execute([password_hash($password, PASSWORD_DEFAULT), $user['id']]);
        }
        $pdo->prepare('UPDATE dashboard_users SET last_login_at = UTC_TIMESTAMP() WHERE id = ?')
            ->execute([$user['id']]);
    } catch (Throwable $error) {
        error_log('[auth] post-login update: ' . $error->getMessage());
    }
}

function auth_user(): ?array
{
    auth_start();
    $user = $_SESSION['auth_user'] ?? null;
    if (!is_array($user)) {
        return null;
    }
    $last = (int) ($_SESSION['auth_last_seen'] ?? 0);
    if (time() - $last > AUTH_IDLE_SECONDS) {
        auth_logout();
        return null;
    }
    $_SESSION['auth_last_seen'] = time();
    return $user;
}

function auth_attempt(string $email, string $password): ?string
{
    auth_start();
    $lockedUntil = (int) ($_SESSION['auth_locked_until'] ?? 0);
    if ($lockedUntil > time()) {
        $minutes = (int) ceil(($lockedUntil - time()) / 60);
        return "Too many attempts. Try again in {$minutes} minute" . ($minutes === 1 ? '' : 's') . '.';
    }

    try {
        $user = auth_find_user($email);
    } catch (Throwable $error) {
        error_log('[auth] ' . $error->getMessage());
        return 'We couldn’t check your account right now. Try again in a moment.';
    }
    $valid = auth_verify_password($user, $password);

    if (!$valid) {
        $attempts = (int) ($_SESSION['auth_attempts'] ?? 0) + 1;
        $_SESSION['auth_attempts'] = $attempts;
        if ($attempts >= AUTH_MAX_ATTEMPTS) {
            $_SESSION['auth_attempts'] = 0;
            $_SESSION['auth_locked_until'] = time() + AUTH_LOCK_SECONDS;
        }
        return 'That email and password don’t match.';
    }

    session_regenerate_id(true); // evita session fixation
    unset($_SESSION['auth_attempts'], $_SESSION['auth_locked_until']);
    $_SESSION['auth_user'] = ['id' => $user['id'], 'email' => $user['email'], 'name' => $user['name'], 'role' => auth_role_of($user)];
    $_SESSION['auth_last_seen'] = time();
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    auth_after_login($user, $password);
    return null;
}

function auth_logout(): void
{
    auth_start();
    $_SESSION = [];
    $params = session_get_cookie_params();
    setcookie(session_name(), '', [
        'expires' => time() - 3600,
        'path' => $params['path'],
        'secure' => $params['secure'],
        'httponly' => $params['httponly'],
        'samesite' => $params['samesite'] ?: 'Lax',
    ]);
    session_destroy();
}

function auth_csrf_token(): string
{
    auth_start();
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function auth_check_csrf(?string $token): bool
{
    auth_start();
    return is_string($token) && !empty($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $token);
}

function auth_require_page(): array
{
    $user = auth_user();
    if ($user === null) {
        header('Location: login.php', true, 302);
        exit;
    }
    auth_csrf_token();
    session_write_close();
    return $user;
}

/**
 * Identifica quem chama por token de LEITURA (servidor MCP, integrações), sem sessão.
 * Os tokens vêm de MCP_READ_TOKENS no .env (um por pessoa: "ana:token1,bruno:token2"; MCP_READ_TOKEN
 * sozinho ainda vale como "default"). Sem nenhum token configurado, o acesso por token fica desligado.
 * O token vai em "Authorization: Bearer ..."; com $allowQuery também em ?key=... (conectores que só aceitam URL).
 * O usuário devolvido tem o perfil 'mcp_readonly', que não está em AUTH_ROLES e portanto não grava nada.
 * Não reaproveita o FX_REFRESH_TOKEN, que é de escrita. Revogar = tirar a pessoa da lista no .env.
 *
 * @return array{id:int,email:string,name:string,role:string,token:string}|null
 */
function auth_token_identity(bool $allowQuery = false): ?array
{
    $header = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if ($header === '' && function_exists('getallheaders')) {
        foreach (getallheaders() as $name => $value) {
            if (strcasecmp((string) $name, 'Authorization') === 0) {
                $header = (string) $value;
                break;
            }
        }
    }
    $given = '';
    if (preg_match('/^Bearer\s+(\S+)$/i', trim($header), $match)) {
        $given = $match[1];
    } elseif ($allowQuery && isset($_GET['key']) && is_string($_GET['key'])) {
        $given = trim($_GET['key']);
    }
    if ($given === '') {
        return null;
    }
    try {
        $config = require __DIR__ . '/config.php';
    } catch (Throwable $error) {
        error_log('[auth] token: ' . $error->getMessage());
        return null;
    }
    $found = null;
    foreach ((array) ($config['mcp']['tokens'] ?? []) as $name => $token) {
        // Percorre a lista toda (sem parar no primeiro acerto) para o tempo de resposta não revelar a posição.
        if ($token !== '' && hash_equals((string) $token, $given)) {
            $found = (string) $name;
        }
    }
    if ($found === null) {
        return null;
    }
    return ['id' => 0, 'email' => 'mcp:' . $found, 'name' => 'MCP (' . $found . ')', 'role' => 'mcp_readonly', 'token' => $given];
}

/** Para os endpoints do dashboard: token de leitura só vale em GET/HEAD. */
function auth_token_user(): ?array
{
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if ($method !== 'GET' && $method !== 'HEAD') {
        return null;
    }
    return auth_token_identity(false);
}

function auth_require_api(): array
{
    $tokenUser = auth_token_user();
    if ($tokenUser !== null) {
        return $tokenUser;
    }
    $user = auth_user();
    if ($user === null) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode(['error' => 'Your session has ended. Sign in again.', 'auth' => false]);
        exit;
    }
    session_write_close();
    return $user;
}

/** Perfil do usuário. Perfil desconhecido não pode gravar nada. Sessões abertas antes da coluna role existir eram todas do admin. */
function auth_role_of(array $user): string
{
    $role = strtolower(trim((string) ($user['role'] ?? 'admin')));
    return $role === '' ? 'admin' : $role;
}

function auth_can(array $user, string $permission): bool
{
    return in_array($permission, AUTH_ROLES[auth_role_of($user)] ?? [], true);
}

/** Para endpoints que gravam: 403 se o perfil não tem a permissão. */
function auth_require_permission(array $user, string $permission): void
{
    if (auth_can($user, $permission)) {
        return;
    }
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['error' => 'Your account can view this data but not change it.', 'ok' => false]);
    exit;
}
