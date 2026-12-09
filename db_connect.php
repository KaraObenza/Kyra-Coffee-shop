<?php

function kyraPgTranslate(string $sql): string
{
    $sql = str_replace('`', '', $sql);
    $sql = preg_replace('/\bCURDATE\(\)/i', 'CURRENT_DATE', $sql);
    $sql = preg_replace('/\bNOW\(\)/i', 'CURRENT_TIMESTAMP', $sql);
    $sql = preg_replace('/\bYEAR\(([^()]*)\)/i', 'EXTRACT(YEAR FROM $1)', $sql);
    $sql = preg_replace('/\bMONTH\(([^()]*)\)/i', 'EXTRACT(MONTH FROM $1)', $sql);
    $sql = preg_replace('/\bHOUR\(([^()]*)\)/i', 'EXTRACT(HOUR FROM $1)', $sql);
    $sql = preg_replace('/\bDATE\(([^()]*)\)/i', '($1)::date', $sql);
    $sql = preg_replace('/\bDATE_FORMAT\(([^,]+),\s*\'%Y-%m\'\)/i', "TO_CHAR($1, 'YYYY-MM')", $sql);
    $sql = preg_replace('/\bDATE_FORMAT\(([^,]+),\s*\'([^\']+)\'\)/i', "TO_CHAR($1, '$2')", $sql);
    $sql = preg_replace('/\bDATE_ADD\(([^,]+),\s*INTERVAL\s+(\d+)\s+(DAY|MONTH|YEAR)\)/i', "($1 + INTERVAL '$2 $3')", $sql);
    $sql = preg_replace('/\bDATE_SUB\(([^,]+),\s*INTERVAL\s+(\d+)\s+(DAY|MONTH|YEAR)\)/i', "($1 - INTERVAL '$2 $3')", $sql);
    $sql = preg_replace('/YEARWEEK\(([^,]+),\s*1\)/i', 'EXTRACT(WEEK FROM $1)', $sql);
    $sql = preg_replace('/\bWEEKDAY\(([^()]*)\)/i', 'EXTRACT(ISODOW FROM $1) - 1', $sql);
    $sql = preg_replace_callback(
        '/GROUP_CONCAT\((.*?)\)/is',
        static function ($matches) {
            $inside = preg_replace('/\s+ORDER\s+BY\s+[^,\)]+(?:,\s*[^,\)]+)*\s*/i', '', $matches[1]);
            $inside = preg_replace('/\s+SEPARATOR\s+[\'"][^\'"]*[\'"]/i', '', $inside);
            return "STRING_AGG(($inside)::text, ',')";
        },
        $sql
    );
    $sql = preg_replace('/\bIF\s*\(([^,]+),([^,]+),([^)]+)\)/i', 'CASE WHEN $1 THEN $2 ELSE $3 END', $sql);
    $sql = preg_replace('/\bIFNULL\s*\(([^,]+),([^)]+)\)/i', 'COALESCE($1,$2)', $sql);
    $sql = preg_replace('/\bLIMIT\s+(\d+)\s*,\s*(\d+)\b/i', 'LIMIT $2 OFFSET $1', $sql);

    $placeholder = 0;
    $sql = preg_replace_callback('/\?/', static function () use (&$placeholder) {
        $placeholder++;
        return '$' . $placeholder;
    }, $sql);

    return $sql;
}

class KyraPgResult
{
    public int $num_rows = 0;
    public int $affected_rows = 0;

    private ?PDOStatement $statement;

    public function __construct(?PDOStatement $statement = null)
    {
        $this->statement = $statement;
        if ($statement !== null) {
            $this->affected_rows = $statement->rowCount();
            if (stripos(ltrim((string) $statement->queryString), 'SELECT') === 0
                || stripos(ltrim((string) $statement->queryString), 'WITH') === 0) {
                $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
                $this->rows = $rows;
                $this->num_rows = count($rows);
            } else {
                $this->rows = [];
            }
        } else {
            $this->rows = [];
        }
    }

    private array $rows;
    private int $position = 0;

    public function fetch_assoc(): ?array
    {
        if (!isset($this->rows[$this->position])) {
            return null;
        }
        return $this->rows[$this->position++];
    }

    public function fetch_all(int $mode = PDO::FETCH_ASSOC): array
    {
        return $this->rows;
    }

    public function fetch_object(): ?object
    {
        $row = $this->fetch_assoc();
        return $row === null ? null : (object) $row;
    }
}

class KyraPgStatement
{
    private PDO $pdo;
    private PDOStatement $statement;
    private array $params = [];
    private string $sql;

    public function __construct(PDO $pdo, string $sql)
    {
        $this->pdo = $pdo;
        $this->sql = kyraPgTranslate($sql);
        $this->statement = $pdo->prepare($this->sql);
    }

    public function bind_param(string $types, &...$values): bool
    {
        $this->params = array_values($values);
        return true;
    }

    public function execute(?array $params = null): bool
    {
        $params = $params ?? $this->params;
        $bound = [];
        foreach (array_values($params) as $index => $value) {
            $bound[$index + 1] = $value;
        }
        return $this->statement->execute($bound);
    }

    public function get_result(): KyraPgResult
    {
        return new KyraPgResult($this->statement);
    }

    public function close(): void
    {
        // PDO statements are released when the object is destroyed.
    }
}

class KyraPgConnection
{
    public ?string $connect_error = null;
    public int $affected_rows = 0;
    public string|int $insert_id = 0;

    private PDO $pdo;

    public function __construct(string $databaseUrl)
    {
        $parts = parse_url($databaseUrl);
        if ($parts === false || !isset($parts['host'], $parts['path'])) {
            throw new RuntimeException('Invalid PostgreSQL database URL');
        }

        $host = $parts['host'];
        $port = $parts['port'] ?? 5432;
        $database = ltrim($parts['path'], '/');
        $user = rawurldecode($parts['user'] ?? '');
        $password = rawurldecode($parts['pass'] ?? '');
        $dsn = "pgsql:host={$host};port={$port};dbname={$database};sslmode=require";

        $this->pdo = new PDO($dsn, $user, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    }

    public function set_charset(string $charset): bool
    {
        $this->pdo->exec("SET NAMES " . strtoupper($charset));
        return true;
    }

    public function prepare(string $sql): KyraPgStatement
    {
        return new KyraPgStatement($this->pdo, $sql);
    }

    public function query(string $sql): KyraPgResult|false
    {
        try {
            $translated = kyraPgTranslate($sql);
            $statement = $this->pdo->query($translated);
            $this->affected_rows = $statement->rowCount();
            return new KyraPgResult($statement);
        } catch (Throwable $error) {
            $this->connect_error = $error->getMessage();
            throw $error;
        }
    }

    public function real_escape_string(string $value): string
    {
        return str_replace(["'", "\0"], ["''", ''], $value);
    }

    public function begin_transaction(): bool
    {
        return $this->pdo->beginTransaction();
    }

    public function commit(): bool
    {
        return $this->pdo->commit();
    }

    public function rollback(): bool
    {
        return $this->pdo->rollBack();
    }

    public function close(): bool
    {
        unset($this->pdo);
        return true;
    }
}

$databaseUrl = getenv('DATABASE_URL')
    ?: getenv('SUPABASE_DATABASE_URL')
    ?: getenv('SUPABASE_DB_URL');

if ($databaseUrl && preg_match('/^postgres(?:ql)?:\/\//i', $databaseUrl)) {
    $conn = new KyraPgConnection($databaseUrl);
} else {
    $servername = getenv('DB_HOST') ?: 'localhost';
    $username = getenv('DB_USER') ?: 'root';
    $password = getenv('DB_PASSWORD') ?: '';
    $dbname = getenv('DB_NAME') ?: 'kylyn_cafe';
    $port = (int) (getenv('DB_PORT') ?: 3306);

    $conn = new mysqli($servername, $username, $password, $dbname, $port);

    if ($conn->connect_error) {
        die("Connection failed: " . $conn->connect_error);
    }

    $conn->set_charset("utf8mb4");
}