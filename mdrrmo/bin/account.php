<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/includes/bootstrap.php';

function provision_account(string $role, string $email, string $firstName, string $lastName, bool $demo): array
{
    $password = bin2hex(random_bytes(16));
    $hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);

    query(
        "INSERT INTO users (role, email, password_hash, first_name, last_name, phone, region, province,
         municipality, barangay, purok, purok_confirmed, status, verified_at)
         VALUES (?, ?, ?, ?, ?, '', ?, ?, ?, ?, ?, 1, 'active', CURRENT_TIMESTAMP)",
        [
            $role, $email, $hash, $firstName, $lastName, 'SOCCSKSARGEN (Region XII)',
            'South Cotabato', 'Polomolok', $demo ? 'Poblacion' : '', $demo ? 'Demo purok' : '',
        ]
    );
    audit($demo ? 'account.demo_created' : 'account.staff_created', 'user', (int) db()->lastInsertId());
    return [$role, $email, $password];
}

try {
    $command = $argv[1] ?? '';
    if ($command === 'demo' && count($argv) === 2) {
        $accounts = transaction(function (): array {
            $suffix = bin2hex(random_bytes(4));
            return [
                provision_account('admin', "admin-{$suffix}@demo.invalid", 'Demo', 'Admin', true),
                provision_account('donor', "donor-{$suffix}@demo.invalid", 'Demo', 'Donor', true),
                provision_account('beneficiary', "beneficiary-{$suffix}@demo.invalid", 'Demo', 'Beneficiary', true),
            ];
        });
        fwrite(STDOUT, "DEMO ONLY — local testing accounts\n");
    } elseif ($command === 'create-admin' && count($argv) === 5) {
        $email = strtolower(trim($argv[2]));
        $firstName = trim($argv[3]);
        $lastName = trim($argv[4]);
        if (
            strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false
            || $firstName === '' || mb_strlen($firstName) > 100 || $lastName === '' || mb_strlen($lastName) > 100
            || preg_match('/[\x00-\x1F\x7F]/', $firstName . $lastName)
        ) {
            throw new InvalidArgumentException('Enter a valid email address and the staff member’s name.');
        }

        $accounts = transaction(fn (): array => [provision_account('admin', $email, $firstName, $lastName, false)]);
        fwrite(STDOUT, "Staff account created. Save the generated password securely.\n");
    } else {
        fwrite(STDERR, "Usage\n  php bin/account.php create-admin EMAIL FIRST_NAME LAST_NAME\n  php bin/account.php demo\n");
        exit(1);
    }

    foreach ($accounts as [$role, $email, $password]) {
        fwrite(STDOUT, sprintf("%s\t%s\t%s\n", $role, $email, $password));
    }
} catch (InvalidArgumentException $exception) {
    fwrite(STDERR, $exception->getMessage() . PHP_EOL);
    exit(1);
} catch (Throwable $exception) {
    fwrite(STDERR, "Account setup failed. Check the database configuration and whether the staff email already exists.\n");
    error_log($exception::class . ' ' . $exception->getCode());
    exit(1);
}
