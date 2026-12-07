<?php
// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

try {
    $host = getenv('DATABASE_HOST');
    $database = getenv('DATABASE_NAME');
    if ($host !== 'db' || !is_string($database) || !preg_match('/^sp_ui_[0-9a-f]{12}$/D', $database)) {
        throw new RuntimeException('Run-owned database required');
    }

    $fixture = json_decode(file_get_contents(__DIR__ . '/../fixtures/e2e-fixture.json'), true, flags: JSON_THROW_ON_ERROR);
    $expectedUser = $fixture['ids']['users']['demo'];
    $expectedGroup = $fixture['ids']['groups']['restricted'];
    $pdo = new PDO(
        sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $host, $database),
        getenv('DATABASE_USER'),
        getenv('DATABASE_PASSWORD'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );

    $query = $pdo->prepare(
        'SELECT a.name, a.userId, a.userGroupId, a.url, a.notes, c.name AS client, g.name AS category '
        . 'FROM Account a JOIN Client c ON c.id = a.clientId JOIN Category g ON g.id = a.categoryId '
        . 'WHERE a.name LIKE ? ORDER BY a.name'
    );
    $query->execute(['Disposable Import %']);
    $rows = $query->fetchAll(PDO::FETCH_ASSOC);
    if (array_column($rows, 'name') !== [
        'Disposable Import CSV', 'Disposable Import Mixed XML', 'Disposable Import Partial Good', 'Disposable Import XML'
    ]) {
        throw new RuntimeException('Expected exactly four imported accounts with the rejected and rolled-back rows absent');
    }

    foreach ($rows as $row) {
        $isXml = str_ends_with($row['name'], ' XML');
        if ((int)$row['userId'] !== $expectedUser || (int)$row['userGroupId'] !== $expectedGroup
            || $row['url'] !== 'https://fixture.invalid' || $row['notes'] !== 'Synthetic verification metadata'
            || $row['client'] !== ($isXml ? 'KeePass' : 'Disposable Import Client')
            || $row['category'] !== ($isXml ? 'Disposable XML Category' : 'Disposable Import Category')
        ) {
            throw new RuntimeException('Persisted account assignment or non-secret metadata differs from the fixture');
        }
    }

    echo "Database readback passed: exactly 4 accounts, all assigned to the selected user and group; non-secret metadata matched.\n";
} catch (RuntimeException $error) {
    $message = $error instanceof PDOException ? 'Database readback query failed' : $error->getMessage();
    fwrite(STDERR, $message . PHP_EOL);
    exit(1);
}
