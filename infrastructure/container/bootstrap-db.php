<?php

declare(strict_types=1);

// One-off staging provisioning task. Never used by application workloads.
try {
    if (getenv('APP_ENV') !== 'staging' || getenv('DB_USERNAME') !== 'furaia_admin'
        || getenv('DB_SSLMODE') !== 'verify-full') {
        throw new RuntimeException('Invalid bootstrap environment');
    }

    $host = (string) getenv('DB_HOST');

    if (! preg_match('/^[a-zA-Z0-9.-]+$/D', $host)) {
        throw new RuntimeException('Invalid database host');
    }

    $pdo = new PDO(
        'pgsql:host='.$host.';port=5432;dbname=furaia;connect_timeout=10;sslmode=verify-full;sslrootcert=/etc/ssl/certs/rds-global-bundle.pem',
        'furaia_admin',
        (string) getenv('DB_PASSWORD'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
    $pdo->beginTransaction();

    foreach (['furaia_migrator' => 'BOOTSTRAP_MIGRATOR_PASSWORD', 'furaia_app' => 'BOOTSTRAP_APP_PASSWORD'] as $role => $variable) {
        $password = (string) getenv($variable);

        if (strlen($password) < 32) {
            throw new RuntimeException('Missing or invalid bootstrap password');
        }

        $query = $pdo->prepare('SELECT 1 FROM pg_roles WHERE rolname = :role');
        $query->execute(['role' => $role]);

        if ($query->fetchColumn() === false) {
            $pdo->exec('CREATE ROLE '.$role.' LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS PASSWORD '.$pdo->quote($password));
        } else {
            // Updating an existing role's privileges/password requires a separate reviewed rotation.
            throw new RuntimeException('Role already exists; do not rerun provisioning blindly');
        }
    }

    $pdo->exec('REVOKE CREATE ON SCHEMA public FROM PUBLIC');
    $pdo->exec('GRANT CONNECT ON DATABASE furaia TO furaia_migrator, furaia_app');
    $pdo->exec('GRANT USAGE, CREATE ON SCHEMA public TO furaia_migrator');
    $pdo->exec('GRANT USAGE ON SCHEMA public TO furaia_app');
    $pdo->exec('CREATE EXTENSION IF NOT EXISTS pgcrypto');
    $pdo->commit();
    fwrite(STDOUT, "Staging database roles provisioned.\n");
} catch (Throwable) {
    // PDO errors can contain sensitive connection or statement details.
    fwrite(STDERR, "Database role provisioning failed; inspect through the authorized administration path.\n");
    exit(1);
}
