<?php

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../validators/UserValidator.php';

class User
{
    private PDO $pdo;

    // Dummy bcrypt hash for nonexistent accounts.
    // Helps reduce login timing differences.

    private const DUMMY_HASH =
        '$2y$12$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi';

    // ==========================================
    // CONSTRUCTOR
    // ==========================================

    public function __construct()
    {
        $this->pdo = getDatabaseConnection();
    }

    // ==========================================
    // CREATE USER
    // ==========================================

    public function create(array $data): int
    {
        $errors = UserValidator::validateRegistration(
            $data
        );

        if (!empty($errors)) {

            throw new InvalidArgumentException(
                implode(' ', $errors)
            );
        }

        $name = trim($data['name']);

        $email = UserValidator::normaliseEmail(
            $data['email']
        );

        if ($this->emailExists($email)) {

            throw new InvalidArgumentException(
                'Email address is already registered.'
            );
        }

        $passwordHash = password_hash(
            $data['password'],
            PASSWORD_BCRYPT
        );

        $sql = "INSERT INTO users (
                    name,
                    email,
                    password,
                    role
                )
                VALUES (
                    :name,
                    :email,
                    :password,
                    'user'
                )";

        $statement = $this->pdo->prepare($sql);

        try {

            $statement->execute([
                'name' => $name,
                'email' => $email,
                'password' => $passwordHash
            ]);

        } catch (PDOException $e) {

            if (
                (int) ($e->errorInfo[1] ?? 0) === 1062
            ) {

                throw new InvalidArgumentException(
                    'Email address is already registered.'
                );
            }

            throw $e;
        }

        return (int) $this->pdo->lastInsertId();
    }

    // ==========================================
    // AUTHENTICATE USER
    // ==========================================

    public function authenticate(
        array $data
    ): ?array {

        $errors = UserValidator::validateLogin(
            $data
        );

        if (!empty($errors)) {

            return null;
        }

        $email = UserValidator::normaliseEmail(
            $data['email']
        );

        $password = $data['password'];

        $sql = "SELECT
                    id,
                    name,
                    email,
                    password,
                    role,
                    created_at
                FROM users
                WHERE email = :email
                LIMIT 1";

        $statement = $this->pdo->prepare($sql);

        $statement->execute([
            'email' => $email
        ]);

        $user = $statement->fetch();

        // Perform password verification even
        // when the account does not exist.

        $hash = $user === false
            ? self::DUMMY_HASH
            : $user['password'];

        $passwordValid = password_verify(
            $password,
            $hash
        );

        if (
            $user === false ||
            !$passwordValid
        ) {

            return null;
        }

        // Upgrade outdated password hashes.

        if (
            password_needs_rehash(
                $user['password'],
                PASSWORD_BCRYPT
            )
        ) {

            $newHash = password_hash(
                $password,
                PASSWORD_BCRYPT
            );

            $updated = $this->updatePasswordHash(
                (int) $user['id'],
                $newHash,
                $user['password']
            );

            if (!$updated) {

                return null;
            }
        }

        // Never return the password hash.

        unset($user['password']);

        return $user;
    }

    // ==========================================
    // UPDATE PASSWORD HASH INTERNALLY
    // ==========================================

    private function updatePasswordHash(
        int $id,
        string $newHash,
        string $oldHash
    ): bool {

        $sql = "UPDATE users
                SET password = :new_password
                WHERE id = :id
                AND BINARY password = :old_password";

        $statement = $this->pdo->prepare($sql);

        $statement->execute([
            'new_password' => $newHash,
            'old_password' => $oldHash,
            'id' => $id
        ]);

        return $statement->rowCount() === 1;
    }

    // ==========================================
    // GET USER BY ID
    // ==========================================

    public function getById(int $id): ?array
    {
        $sql = "SELECT
                    id,
                    name,
                    email,
                    role,
                    created_at
                FROM users
                WHERE id = :id
                LIMIT 1";

        $statement = $this->pdo->prepare($sql);

        $statement->execute([
            'id' => $id
        ]);

        $user = $statement->fetch();

        return $user === false ? null : $user;
    }

    // ==========================================
    // GET USER BY EMAIL
    // ==========================================

    public function getByEmail(
        string $email
    ): ?array {

        $email = UserValidator::normaliseEmail(
            $email
        );

        $sql = "SELECT
                    id,
                    name,
                    email,
                    role,
                    created_at
                FROM users
                WHERE email = :email
                LIMIT 1";

        $statement = $this->pdo->prepare($sql);

        $statement->execute([
            'email' => $email
        ]);

        $user = $statement->fetch();

        return $user === false ? null : $user;
    }

    // ==========================================
    // CHECK WHETHER EMAIL EXISTS
    // ==========================================

    public function emailExists(
        string $email
    ): bool {

        return $this->getByEmail($email) !== null;
    }

    // ==========================================
    // GET ALL USERS
    // ==========================================

    public function getAll(): array
    {
        $sql = "SELECT
                    id,
                    name,
                    email,
                    role,
                    created_at
                FROM users
                ORDER BY id DESC";

        return $this->pdo->query($sql)->fetchAll();
    }

    // ==========================================
    // UPDATE USER PROFILE
    // ==========================================

    public function update(
        int $id,
        array $data
    ): bool {

        $existingUser = $this->getById($id);

        if ($existingUser === null) {

            return false;
        }

        $allowedFields = [
            'name',
            'email'
        ];

        if (empty($data)) {

            throw new InvalidArgumentException(
                'No profile information provided.'
            );
        }

        foreach ($data as $field => $value) {

            if (
                !in_array(
                    $field,
                    $allowedFields,
                    true
                )
            ) {

                throw new InvalidArgumentException(
                    'This profile field cannot be updated.'
                );
            }
        }

        $updatedUser = array_replace(
            $existingUser,
            $data
        );

        $nameError = UserValidator::validateName(
            $updatedUser['name']
        );

        if ($nameError !== null) {

            throw new InvalidArgumentException(
                $nameError
            );
        }

        $emailError = UserValidator::validateEmail(
            $updatedUser['email']
        );

        if ($emailError !== null) {

            throw new InvalidArgumentException(
                $emailError
            );
        }

        $name = trim($updatedUser['name']);

        $email = UserValidator::normaliseEmail(
            $updatedUser['email']
        );

        $emailOwner = $this->getByEmail($email);

        if (
            $emailOwner !== null &&
            (int) $emailOwner['id'] !== $id
        ) {

            throw new InvalidArgumentException(
                'Email address is already registered.'
            );
        }

        $sql = "UPDATE users
                SET
                    name = :name,
                    email = :email
                WHERE id = :id";

        $statement = $this->pdo->prepare($sql);

        try {

            $statement->execute([
                'name' => $name,
                'email' => $email,
                'id' => $id
            ]);

        } catch (PDOException $e) {

            if (
                (int) ($e->errorInfo[1] ?? 0) === 1062
            ) {

                throw new InvalidArgumentException(
                    'Email address is already registered.'
                );
            }

            throw $e;
        }

        return $statement->rowCount() > 0 ||
               $this->getById($id) !== null;
    }

    // ==========================================
    // DELETE USER
    // ==========================================

    public function delete(int $id): bool
    {
        $sql = "DELETE FROM users
                WHERE id = :id";

        $statement = $this->pdo->prepare($sql);

        $statement->execute([
            'id' => $id
        ]);

        return $statement->rowCount() > 0;
    }

    // ==========================================
    // COUNT USERS
    // ==========================================

    public function countUsers(): int
    {
        $sql = "SELECT COUNT(*) FROM users";

        return (int) $this->pdo
            ->query($sql)
            ->fetchColumn();
    }
}