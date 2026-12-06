<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Support\Csrf;
use App\Support\Input;
use App\Support\Session;
use App\Support\View;
use App\Models\AuthModel;
use RuntimeException;
use InvalidArgumentException;

/**
 * Login / logout.
 * Real password check (password_verify + DB) comes in the next step.
 * For now: demo login so you can test redirect + session safely.
 */
final class AuthController
{
    public function __construct(private array $config)
    {}

    public function showLogin(): void
    {
        // New token on each full page render (refresh / first visit)
        Csrf::rotate();

        View::render('auth.login', [
            'basePath' => rtrim($this->config['base_path'], '/'),
            'error' => Session::get('flash_error'),
            'oldEmail' => Session::get('old_email', ''),
            'csrfField' => Csrf::field(),
        ]);
        Session::forget('flash_error');
        Session::forget('old_email');
    }

    public function handleLogin(): void
    {
        $base = rtrim($this->config['base_path'], '/');
        $wantsJson  = $this->wantsJson();

        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST')  {
            $this->fail($wantsJson, 405, 'Method Not Allowed.', $base);
        }

        $len = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
        if ($len > 8192) {
            $this->fail($wantsJson, 413, 'Request Entity Too Large.', $base);
        }

        $contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
        if ($contentType !== ''
            && !str_contains($contentType, 'application/x-www-form-urlencoded')
            && !str_contains($contentType, 'multipart/form-data')) {
            $this->fail($wantsJson, 415, 'Unsupported media type.', $base);
        }

        $token = $_POST['_token'] ?? null;
        // 1) CSRF - reject forged cross-site posts
        if (is_array($token) || !Csrf::validate(is_string($token) ? $token : null)) {
            // Invalid CSRF: still rotate so a stolen old token is useless,
            // and hand the client a usable fresh token for the next try.
            Csrf::rotate();
            $this->fail($wantsJson, 419, 'Invalid session token. Please try again.', $base);
        }

        // Sanitize whole POST bag (or just the fields you need)
        $input = Input::fromRequest('post');
        $email = is_string($input['email'] ?? null) ? strtolower(trim($input['email'])) : '';

        // Passwords: do NOT strip/normalize heavily — validate length only.
        // Prefer reading password from raw POST, then password_verify.
        // Never log passwords. Never htmlspecialchars passwords into HTML.
        $passwordRaw = $_POST['password'] ?? '';
        if (is_array($passwordRaw)) {
            $this->fail($wantsJson, 400, 'Invalid request.', $base);
        }

        $password = (string) $passwordRaw; // never trim passwords

        if ($email === '' || $password === '' || mb_strlen($password) > 128
            || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->fail($wantsJson, 422, 'Those credentials do not match our records.', $base);
        }

        // DEMO ONLY — replace with PDO + password_verify
        $ok = ($email === 'demo@dayfold.test' && $password === 'ChangeMe123!');

        if (!$ok) {
            // Token already consumed above; fail() will expose the new Csrf::token()
            $this->fail($wantsJson, 401, 'Those credentials do not match our records.', $base);
        }

        // Full session id rotation after privilege change
        Session::regenerate();
        // Optional: mint CSRF again after regenerate for any next POST on home
        Csrf::rotate();

        Session::put('user_id', 1);
        Session::put('user_email', $email);

        if ($wantsJson) {
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            echo json_encode([
                'ok' => true,
                'redirect' => $base . '/',
                // not required after redirect, but harmless
                'csrf' => Csrf::token(),
            ], JSON_THROW_ON_ERROR);
            exit;
        }

        header('Location: ' . $base . '/', true, 302);
        exit;
    }

    private function wantsJson(): bool
    {
        $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
        $xhr = $_SERVER['HTTP_X_REQUESTED_WITH'] ?? '';
        return str_contains($accept, 'application/json') || strcasecmp($xhr, 'XMLHttpRequest') === 0;
    }

    public function logout(): void
    {
        $base = rtrim($this->config['base_path'], '/');

        $token = $_POST['_token'] ?? null;
        if (is_array($token) || !Csrf::validate(is_string($token) ? $token : null)) {
            http_response_code(419);
            header('Location: ' . $base . '/', true, 302);
            exit;
        }

        Session::destroy();
        header('Location: ' . $base . '/login', true, 302);
        exit;
    }

    private function fail(bool $wantsJson, int $status, string $message, string $base, string $next = '/login'): never
    {
        if ($wantsJson) {
            http_response_code($status);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            // Always send a fresh CSRF so the next AJAX attempt works
            echo json_encode([
                'ok' => false,
                'message' => $message,
                'csrf' => Csrf::token(),
            ], JSON_THROW_ON_ERROR);
            exit;
        }

        Session::put('flash_error', $message);
        header('Location: ' . $base . $next, true, 302);
        exit;
    }

    public function showRegister(): void
    {
        // New token on each full page render, same as login.
        Csrf::rotate();

        View::render('auth.register', [
            'basePath' => rtrim($this->config['base_path'], '/'),
            'error' => Session::get('flash_error'),
            'oldFirstName' => Session::get('old_first_name', ''),
            'oldLastName' => Session::get('old_last_name', ''),
            'oldEmail' => Session::get('old_email', ''),
            'oldPhone' => Session::get('old_phone', ''),
            'csrfField' => Csrf::field(),
        ]);

        Session::forget('flash_error');
        Session::forget('old_first_name');
        Session::forget('old_last_name');
        Session::forget('old_email');
        Session::forget('old_phone');
    }

    public function handleRegister(): void
    {
        $base = rtrim($this->config['base_path'], '/');
        $wantsJson = $this->wantsJson();

        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            $this->rejectRegister($wantsJson, 405, 'Method not allowed.', $base, [], false);
        }

        $len = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
        if ($len > 16384) {
            $this->rejectRegister($wantsJson, 413, 'Request is too large.', $base, [], false);
        }

        $contentType = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''), 2)[0]));

        $allowedContentTypes = [
            'application/x-www-form-urlencoded',
            'multipart/form-data',
        ];

        if ($contentType !== '' && !in_array($contentType, $allowedContentTypes, true)) {
            $this->rejectRegister($wantsJson, 415, 'Unsupported media type.', $base, [], false);
        }

        if ($this->registerIsLocked()) {
            $this->rejectRegister($wantsJson, 429, 'Too many attempts. Please wait and try again.', $base, [], false);
        }

        $token = $_POST['_token'] ?? null;
        if (is_array($token) || !Csrf::validateAndConsume(is_string($token) ? $token : null)) {
            // Invalid token: rotate so the stolen value cannot be reused.
            $this->rejectRegister($wantsJson, 419, 'Invalid session token. Please try again.', $base, [], false);
        }

        // A hidden field left empty by people. Automated signups usually fill it.
        $honeypot = $_POST['website'] ?? '';
        if (!is_string($honeypot) || $honeypot !== '') {
            $this->rejectRegister($wantsJson, 422, 'An account could not be created with those details.', $base, [], true);
        }

        $input = Input::fromRequest('post');
        $firstName = $this->cleanName($input['first_name'] ?? null);
        $lastName = $this->cleanName($input['last_name'] ?? null);
        $email = $this->cleanEmail($input['email'] ?? null);
        $phone = $this->cleanPhone($input['phone'] ?? null);
        $old = [
            'first_name' => is_string($input['first_name'] ?? null) ? $input['first_name'] : '',
            'last_name' => is_string($input['last_name'] ?? null) ? $input['last_name'] : '',
            'email' => is_string($input['email'] ?? null) ? $input['email'] : '',
            'phone' => is_string($input['phone'] ?? null) ? $input['phone'] : '',
        ];

        $passwordRaw = $_POST['password'] ?? '';

        if (!is_string($passwordRaw)) {
            $this->rejectRegister($wantsJson, 400, 'Invalid request.', $base, $old, true);
        }

        // Do not trim. A space the person typed is part of the secret.
        $password = $passwordRaw;
        $passwordError = $this->passwordError($password, $email ?? '');
        if ($firstName === null || $lastName === null || $email === null || $phone === false || $passwordError !== null) {
            $this->rejectRegister(
                $wantsJson,
                422,
                $passwordError ?? 'Check the name, email, and mobile fields and try again.',
                $base,
                $old,
                true
            );
        }

        // Hash even when the account already exists so the response time stays similar.
        $hash = password_hash($password, defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT);

        if ($hash === false) {
            $this->rejectRegister($wantsJson, 500, 'An account could not be created. Please try again.', $base, $old, false);
        }

        try {
            $auth = new AuthModel();
            $emailTaken = $auth->activeEmailExists($email);
            $phoneTaken = $phone !== null && $auth->activePhoneExists($phone);

            if ($emailTaken || $phoneTaken) {
                $this->rejectRegister($wantsJson, 422, 'An account could not be created with those details.', $base, $old, true);
            }

            $userData = [
                'first_name' => $firstName,
                'last_name' => $lastName,
                'email' => $email,
                'phone' => $phone ?? null,
                'password' => $hash,
                'signup_ip' => $this->clientIp() ?? null,
            ];

            $userId = $auth->insert($userData);
        } catch (RuntimeException | InvalidArgumentException) {
            $this->rejectRegister($wantsJson, 500, 'An account could not be created. Please try again.', $base, $old, false);
        }

        Session::forget('register_attempts');
        Session::forget('register_locked_until');
        Session::regenerate();
        Csrf::rotate();

        if ($wantsJson) {
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            echo json_encode([
                'ok' => true,
                'redirect' => $base . '/login',
                'csrf' => Csrf::token(),
            ], JSON_THROW_ON_ERROR);
            exit;
        }

        header('Location: ' . $base . '/login', true, 302);
        exit;
    }

    /**
     * Every rejected registration replaces the CSRF token before the response.
     * The JSON body carries that new token. Counting is only for real form posts.
     *
     * @param array{first_name?: string, last_name?: string, email?: string, phone?: string} $old
     */
    private function rejectRegister(bool $wantsJson, int $status, string $message, string $base, array $old, bool $countAttempt): never
    {
        Csrf::rotate();

        if ($countAttempt) {
            $attempts = (int) Session::get('register_attempts', 0) + 1;
            Session::put('register_attempts', $attempts);
            if ($attempts >= 8) {
                Session::put('register_locked_until', time() + 900);
                Session::put('register_attempts', 0);
            }
        }

        foreach (['first_name', 'last_name', 'email', 'phone'] as $field) {
            if (isset($old[$field]) && is_string($old[$field])) {
                Session::put('old_' . $field, mb_substr($old[$field], 0, 254));
            }
        }

        $this->fail($wantsJson, $status, $message, $base, '/register');
    }

    private function registerIsLocked(): bool
    {
        $until = Session::get('register_locked_until');

        return is_int($until) && $until > time();
    }

    private function cleanName(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);
        if ($value === '' || mb_strlen($value) > 80) {
            return null;
        }

        if (preg_match("/^[\\p{L}\\p{M}][\\p{L}\\p{M}' -]{0,79}$/u", $value) !== 1) {
            return null;
        }

        return $value;
    }

    private function cleanEmail(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $value = strtolower(trim($value));
        if ($value === '' || mb_strlen($value) > 254 || preg_match('/\s/', $value) === 1) {
            return null;
        }

        return filter_var($value, FILTER_VALIDATE_EMAIL) !== false ? $value : null;
    }

    /** @return string|null|false Null means omitted. False means present but invalid. */
    private function cleanPhone(mixed $value): string|null|false
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value)) {
            return false;
        }

        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if (mb_strlen($value) > 20) {
            return false;
        }

        $compact = preg_replace('/[\s().-]/', '', $value) ?? '';

        return preg_match('/^\+?[0-9]{8,15}$/', $compact) === 1 ? $value : false;
    }

    private function passwordError(string $password, string $email): ?string
    {
        $length = mb_strlen($password);
        if ($length < 8 || $length > 128 || trim($password) === '') {
            return 'Use a password of 8 to 128 characters.';
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $password) === 1) {
            return 'Use a password of 8 to 128 characters.';
        }
        if ($email !== '' && strtolower($password) === $email) {
            return 'Do not use your email address as the password.';
        }

        return null;
    }

    private function clientIp(): ?string
    {
        $ip = $_SERVER['REMOTE_ADDR'] ?? '';
        if (!is_string($ip) || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return null;
        }

        return $ip;
    }
}
