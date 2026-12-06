<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Database;
use InvalidArgumentException;

final class AuthModel
{
    /**
     * True when an active account already uses this email.
     * A soft-deleted row does not count, so that address can be registered again.
     */
    public function activeEmailExists(string $email): bool
    {
        $this->assertEmail($email);

        $found = Database::connection()->value(
            'SELECT 1 FROM users WHERE email = :email AND deleted_at IS NULL LIMIT 1',
            ['email' => $email]
        );

        return $found !== null;
    }

    /**
     * True when an active account already uses this phone.
     */
    public function activePhoneExists(string $phone): bool
    {
        $this->assertPhone($phone);

        $found = Database::connection()->value(
            'SELECT 1 FROM users WHERE phone = :phone AND deleted_at IS NULL LIMIT 1',
            ['phone' => $phone]
        );

        return $found !== null;
    }

    /**
     * Insert one active account and return its ID.
     * The ID stays a string because the column is a large integer.
     *
     * @param array{
     *     first_name: string,
     *     last_name: string,
     *     email: string,
     *     phone: ?string,
     *     password: string,
     *     signup_ip: ?string
     * } $userData
     */
    public function insert(array $userData): string {
        $this->assertName($userData['first_name']);
        $this->assertName($userData['last_name']);
        $this->assertEmail($userData['email']);

        if ($userData['phone'] !== null) {
            $this->assertPhone($userData['phone']);
        }

        $this->assertPasswordHash($userData['password']);
        if ($userData['signup_ip'] !== null && filter_var($userData['signup_ip'], FILTER_VALIDATE_IP) === false) {
            throw new InvalidArgumentException('Invalid IP address');
        }

        $db = Database::connection();
        $db->execute(
            'INSERT INTO users
                (uuid, first_name, last_name, email, phone, password, signup_ip, password_updated_at, status)
             VALUES
                (:uuid, :first_name, :last_name, :email, :phone, :password, INET6_ATON(:signup_ip), UTC_TIMESTAMP(), :status)',
            [
                'uuid' => $this->uuid4(),
                'first_name' => $userData['first_name'],
                'last_name' => $userData['last_name'],
                'email' => $userData['email'],
                'phone' => $userData['phone'],
                'password' => $userData['password'],
                'signup_ip' => $userData['signup_ip'],
                'status' => 'active',
            ]
        );

        return $db->lastInsertId();
    }

    private function assertName(string $name): void
    {
        if ($name === '' || mb_strlen($name) > 80) {
            throw new InvalidArgumentException('Name is not valid.');
        }
    }

    private function assertEmail(string $email): void
    {
        if (mb_strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('Email is not valid.');
        }
    }

    private function assertPhone(string $phone): void
    {
        if (mb_strlen($phone) > 20) {
            throw new InvalidArgumentException('Phone is not valid.');
        }
    }

    /**
     * Refuse a raw password. Argon2id and bcrypt hashes both start with $.
     */
    private function assertPasswordHash(string $hash): void
    {
        $isArgon = str_starts_with($hash, '$argon2');
        $isBcrypt = str_starts_with($hash, '$2');
        if ((!$isArgon && !$isBcrypt) || strlen($hash) > 255) {
            throw new InvalidArgumentException('Password hash is not valid.');
        }
    }

    private function uuid4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12)
        );
    }
}
