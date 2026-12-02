<?php
// admin/backup.php — Real SQL dump download + functional restore
declare(strict_types=1);
require __DIR__ . '/admin_guard.php';

function backup_db(): PDO {
    static $c = null;
    if ($c instanceof PDO) return $c;
    require __DIR__ . '/../db.php';
    $c = $pdo;
    $c->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $c->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    return $c;
}

function backup_db_name(PDO $pdo): string {
    try { return (string)$pdo->query('SELECT DATABASE()')->fetchColumn(); }
    catch (Throwable $e) { return ''; }
}

function backup_mysql_conn(PDO $pdo): array {
    $dbname = backup_db_name($pdo);
    $host = getenv('DB_HOST') ?: '127.0.0.1';
    $port = getenv('DB_PORT') ?: '3306';
    $user = getenv('DB_USER') ?: '';
    $pass = getenv('DB_PASS') ?: '';

    try {
        $ref = new ReflectionObject($pdo);
        if ($ref->hasProperty('dsn')) {
            $p = $ref->getProperty('dsn'); $p->setAccessible(true);
            $dsn = (string)$p->getValue($pdo);
            foreach (explode(';', $dsn) as $kv) {
                [$k, $v] = array_pad(explode('=', $kv, 2), 2, '');
                $k = strtolower(trim($k));
                if ($k === 'host')   $host = $v;
                if ($k === 'port')   $port = $v;
                if ($k === 'dbname') $dbname = $v;
            }
        }
    } catch (Throwable $e) { /* ignore */ }

    return [$host, $port, $user, $pass, $dbname];
}

function backup_find_binary(string $name): ?string {
    foreach (["/usr/bin/$name", "/usr/local/bin/$name", "/opt/homebrew/bin/$name"] as $cand) {
        if (is_executable($cand)) return $cand;
    }
    $which = @shell_exec('command -v ' . escapeshellarg($name) . ' 2>/dev/null');
    if (is_string($which) && trim($which) !== '') return trim($which);
    return null;
}

function backup_run_mysqldump(string $bin, string $host, string $port, string $user, string $pass, string $db, string $out): bool {
    $cmd = escapeshellcmd($bin)
         . ' --single-transaction --quick --skip-lock-tables --routines --triggers --events'
         . ' --host=' . escapeshellarg($host)
         . ' --port=' . escapeshellarg($port)
         . ' --user=' . escapeshellarg($user)
         . ' ' . escapeshellarg($db)
         . ' > ' . escapeshellarg($out);

    $env = $pass !== '' ? ['MYSQL_PWD' => $pass] : [];
    $proc = @proc_open($cmd, [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ], $pipes, null, $env ? array_merge($_ENV, $env) : null);

    if (!is_resource($proc)) return false;
    fclose($pipes[0]);
    stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    $code = proc_close($proc);
    if ($code !== 0 && $err !== '') error_log('mysqldump: ' . $err);
    return $code === 0;
}

function backup_php_dump_to_file(PDO $pdo, string $path): void {
    $fh = fopen($path, 'wb');
    if (!$fh) throw new RuntimeException('Cannot open temp file for writing.');
    try {
        $dbname = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
        fwrite($fh, "-- Crabkidz full database backup\n");
        fwrite($fh, "-- Database : $dbname\n");
        fwrite($fh, "-- Generated: " . date('Y-m-d H:i:s') . "\n\n");
        fwrite($fh, "SET NAMES utf8mb4;\n");
        fwrite($fh, "SET FOREIGN_KEY_CHECKS=0;\n\n");

        $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        foreach ($tables as $t) {
            $create = $pdo->query("SHOW CREATE TABLE `$t`")->fetch();
            fwrite($fh, "DROP TABLE IF EXISTS `$t`;\n");
            fwrite($fh, $create['Create Table'] . ";\n\n");

            $stmt = $pdo->query("SELECT * FROM `$t`");
            $cols = null; $colList = '';
            $buffer = []; $bufferSize = 0;

            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                if ($cols === null) {
                    $cols    = array_keys($row);
                    $colList = '`' . implode('`,`', $cols) . '`';
                }
                $vals = [];
                foreach ($row as $v) {
                    if ($v === null) { $vals[] = 'NULL'; continue; }
                    if (is_string($v) && preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $v)) {
                        $vals[] = '0x' . bin2hex($v);
                    } else {
                        $vals[] = $pdo->quote((string)$v);
                    }
                }
                $buffer[]    = '(' . implode(',', $vals) . ')';
                $bufferSize += strlen(end($buffer));
                if (count($buffer) >= 200 || $bufferSize > 512 * 1024) {
                    fwrite($fh, "INSERT INTO `$t` ($colList) VALUES\n" . implode(",\n", $buffer) . ";\n");
                    $buffer = []; $bufferSize = 0;
                }
            }
            if ($buffer) {
                fwrite($fh, "INSERT INTO `$t` ($colList) VALUES\n" . implode(",\n", $buffer) . ";\n");
            }
            fwrite($fh, "\n");
        }
        fwrite($fh, "SET FOREIGN_KEY_CHECKS=1;\n");
    } finally {
        fclose($fh);
    }
}

function backup_snapshot_to_temp(PDO $pdo): ?string {
    $tmp = tempnam(sys_get_temp_dir(), 'ckbak_');
    if ($tmp === false) return null;

    [$host, $port, $user, $pass, $dbname] = backup_mysql_conn($pdo);
    $mysqldump = backup_find_binary('mysqldump');
    if ($mysqldump !== null && $dbname !== '') {
        $ok = backup_run_mysqldump($mysqldump, $host, $port, $user, $pass, $dbname, $tmp);
        if ($ok && filesize($tmp) > 0) return $tmp;
    }

    try {
        backup_php_dump_to_file($pdo, $tmp);
        if (filesize($tmp) > 0) return $tmp;
    } catch (Throwable $e) {
        error_log('PHP snapshot dump failed: ' . $e->getMessage());
    }
    @unlink($tmp);
    return null;
}

function backup_restore_file(PDO $pdo, string $sqlPath): array {
    [$host, $port, $user, $pass, $dbname] = backup_mysql_conn($pdo);
    $mysql = backup_find_binary('mysql');

    if ($mysql !== null && $dbname !== '') {
        $cmd = escapeshellcmd($mysql)
             . ' --host=' . escapeshellarg($host)
             . ' --port=' . escapeshellarg($port)
             . ' --user=' . escapeshellarg($user)
             . ' ' . escapeshellarg($dbname)
             . ' < ' . escapeshellarg($sqlPath);

        $env = $pass !== '' ? ['MYSQL_PWD' => $pass] : [];
        $proc = @proc_open($cmd, [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes, null, $env ? array_merge($_ENV, $env) : null);

        if (is_resource($proc)) {
            fclose($pipes[0]);
            stream_get_contents($pipes[1]);
            $err = stream_get_contents($pipes[2]);
            fclose($pipes[1]); fclose($pipes[2]);
            $code = proc_close($proc);
            if ($code === 0) {
                return ['ok' => true, 'method' => 'mysql-client', 'bytes' => (int)filesize($sqlPath)];
            }
            return ['ok' => false, 'message' => trim($err) ?: 'mysql client exited with code ' . $code];
        }
    }

    return backup_restore_via_pdo($pdo, $sqlPath);
}

function backup_restore_via_pdo(PDO $pdo, string $sqlPath): array {
    $fh = fopen($sqlPath, 'rb');
    if (!$fh) return ['ok' => false, 'message' => 'Cannot open uploaded file.'];

    $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
    $pdo->exec("SET SQL_MODE='NO_AUTO_VALUE_ON_ZERO'");

    $delimiter = ';';
    $statement = '';
    $inString  = false;
    $quoteChar = '';
    $escaped   = false;
    $bytes     = 0;
    $count     = 0;
    $lineNo    = 0;

    try {
        while (!feof($fh)) {
            $chunk = fread($fh, 8192);
            if ($chunk === false) break;
            $bytes += strlen($chunk);

            $len = strlen($chunk);
            for ($i = 0; $i < $len; $i++) {
                $c = $chunk[$i];

                if (!$inString && $c === "\n") {
                    $lineNo++;
                    $trim = ltrim($statement);
                    if (preg_match('/^DELIMITER\s+(\S+)/i', $trim, $m)) {
                        $delimiter = $m[1];
                        $statement = '';
                        continue;
                    }
                }

                if ($inString) {
                    if ($escaped) { $escaped = false; $statement .= $c; continue; }
                    if ($c === '\\') { $escaped = true; $statement .= $c; continue; }
                    if ($c === $quoteChar) { $inString = false; $statement .= $c; continue; }
                    $statement .= $c;
                    continue;
                }

                if ($c === "'" || $c === '"' || $c === '`') {
                    $inString = true; $quoteChar = $c; $statement .= $c; continue;
                }

                if ($c === '-' && substr($chunk, $i, 3) === '-- ') {
                    $eol = strpos($chunk, "\n", $i);
                    if ($eol === false) { $statement .= substr($chunk, $i); break; }
                    $statement .= substr($chunk, $i, $eol - $i);
                    $i = $eol;
                    continue;
                }
                if ($c === '#') {
                    $eol = strpos($chunk, "\n", $i);
                    if ($eol === false) break;
                    $i = $eol;
                    continue;
                }
                if ($c === '/' && substr($chunk, $i, 2) === '/*') {
                    $end = strpos($chunk, '*/', $i + 2);
                    if ($end === false) { $i = $len; break; }
                    $i = $end + 1;
                    continue;
                }

                $statement .= $c;

                $dLen = strlen($delimiter);
                if ($dLen === 1 && $c === $delimiter) {
                    $run = trim($statement);
                    if ($run !== '' && $run !== ';') {
                        $pdo->exec($run);
                        $count++;
                    }
                    $statement = '';
                    continue;
                }
                if ($dLen > 1) {
                    if (substr($statement, -$dLen) === $delimiter) {
                        $run = trim(substr($statement, 0, -$dLen));
                        if ($run !== '') {
                            $pdo->exec($run);
                            $count++;
                        }
                        $statement = '';
                    }
                }
            }
        }

        $run = trim($statement);
        if ($run !== '' && $run !== ';') {
            $pdo->exec($run);
            $count++;
        }

        $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
        return ['ok' => true, 'method' => 'php', 'statements' => $count, 'bytes' => $bytes];
    } catch (Throwable $e) {
        try { $pdo->exec('SET FOREIGN_KEY_CHECKS=1'); } catch (Throwable $e2) {}
        return ['ok' => false, 'message' => $e->getMessage() . ' (around line ' . $lineNo . ')'];
    } finally {
        fclose($fh);
    }
}

$action = $_GET['action'] ?? $_POST['action'] ?? '';

/* ---------- DOWNLOAD ---------- */
if ($action === 'download') {
    if (!hash_equals(csrf_token(), (string)($_GET['token'] ?? ''))) {
        http_response_code(403);
        exit('Invalid token.');
    }

    $pdo      = backup_db();
    $dbname   = backup_db_name($pdo);
    $filename = 'crabkidz-backup-' . date('Ymd-His') . '.sql';

    [$host, $port, $user, $pass, $dbnameFromDsn] = backup_mysql_conn($pdo);
    if ($dbnameFromDsn !== '') $dbname = $dbnameFromDsn;

    $mysqldump = backup_find_binary('mysqldump');

    if ($mysqldump !== null && $dbname !== '') {
        header('Content-Type: application/sql');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Cache-Control: no-store, no-cache, must-revalidate');
        header('Pragma: no-cache');

        $cmd = escapeshellcmd($mysqldump)
             . ' --single-transaction --quick --skip-lock-tables --routines --triggers --events'
             . ' --host=' . escapeshellarg($host)
             . ' --port=' . escapeshellarg($port)
             . ' --user=' . escapeshellarg($user)
             . ' ' . escapeshellarg($dbname);

        $env = $pass !== '' ? ['MYSQL_PWD' => $pass] : [];
        $proc = @proc_open($cmd, [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes, null, $env ? array_merge($_ENV, $env) : null);

        if (is_resource($proc)) {
            fclose($pipes[0]);
            while (!feof($pipes[1])) {
                echo fread($pipes[1], 8192);
                flush();
            }
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]); fclose($pipes[2]);
            $code = proc_close($proc);
            if ($code !== 0 && $stderr !== '') {
                error_log('mysqldump failed: ' . $stderr);
            }
            exit;
        }
    }

    // PHP fallback — full streaming dump
    header('Content-Type: application/sql');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('Pragma: no-cache');

    $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);

    echo "-- Crabkidz full database backup\n";
    echo "-- Database : " . $dbname . "\n";
    echo "-- Generated: " . date('Y-m-d H:i:s') . "\n";
    echo "-- Server   : " . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . "\n\n";
    echo "SET NAMES utf8mb4;\n";
    echo "SET FOREIGN_KEY_CHECKS=0;\n";
    echo "SET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n\n";

    foreach ($tables as $t) {
        $create = $pdo->query("SHOW CREATE TABLE `$t`")->fetch();
        echo "DROP TABLE IF EXISTS `$t`;\n";
        echo $create['Create Table'] . ";\n\n";

        $stmt = $pdo->query("SELECT * FROM `$t`");
        $cols = null; $colList = '';
        $buffer = []; $bufferSize = 0;

        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if ($cols === null) {
                $cols    = array_keys($row);
                $colList = '`' . implode('`,`', $cols) . '`';
            }
            $vals = [];
            foreach ($row as $v) {
                if ($v === null) { $vals[] = 'NULL'; continue; }
                if (is_string($v) && preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $v)) {
                    $vals[] = '0x' . bin2hex($v);
                } else {
                    $vals[] = $pdo->quote((string)$v);
                }
            }
            $buffer[]    = '(' . implode(',', $vals) . ')';
            $bufferSize += strlen(end($buffer));

            if (count($buffer) >= 200 || $bufferSize > 512 * 1024) {
                echo "INSERT INTO `$t` ($colList) VALUES\n" . implode(",\n", $buffer) . ";\n";
                $buffer = []; $bufferSize = 0;
                flush();
            }
        }
        if ($buffer) {
            echo "INSERT INTO `$t` ($colList) VALUES\n" . implode(",\n", $buffer) . ";\n";
        }
        echo "\n";
    }

    echo "SET FOREIGN_KEY_CHECKS=1;\n";
    exit;
}

/* ---------- RESTORE ---------- */
if ($action === 'restore') {
    header('Content-Type: application/json; charset=utf-8');
    if (!hash_equals(csrf_token(), (string)($_POST['csrf'] ?? ''))) {
        echo json_encode(['ok' => false, 'message' => 'Invalid token.']);
        exit;
    }
    if (empty($_FILES['file']['tmp_name']) || ($_FILES['file']['error'] ?? 1) !== UPLOAD_ERR_OK) {
        echo json_encode(['ok' => false, 'message' => 'Upload failed or no file received.']);
        exit;
    }
    $size = (int)($_FILES['file']['size'] ?? 0);
    if ($size <= 0 || $size > 200 * 1024 * 1024) {
        echo json_encode(['ok' => false, 'message' => 'File is empty or larger than 200 MB.']);
        exit;
    }

    $tmpPath = (string)$_FILES['file']['tmp_name'];
    $pdo     = backup_db();

    $safetyFile = null;
    try {
        $safetyFile = backup_snapshot_to_temp($pdo);
    } catch (Throwable $e) {
        error_log('Safety snapshot failed: ' . $e->getMessage());
    }
    if ($safetyFile === null || !is_file($safetyFile)) {
        echo json_encode([
            'ok' => false,
            'message' => 'Could not take a safety snapshot of the current database, so the restore was aborted. Nothing was changed.',
        ]);
        exit;
    }

    try {
        $result = backup_restore_file($pdo, $tmpPath);

        if (!$result['ok']) {
            $rollback = false;
            try {
                $rb = backup_restore_file($pdo, $safetyFile);
                if (!empty($rb['ok'])) $rollback = true;
            } catch (Throwable $e) {
                error_log('Rollback failed: ' . $e->getMessage());
            }
            @unlink($safetyFile);
            echo json_encode([
                'ok'      => false,
                'message' => 'Restore failed: ' . ($result['message'] ?? 'unknown error')
                           . ($rollback ? ' — your previous data was restored automatically.'
                                        : ' — automatic rollback ALSO failed; please restore your safety snapshot manually.'),
            ]);
            exit;
        }

        @unlink($safetyFile);
        echo json_encode([
            'ok'         => true,
            'statements' => $result['statements'] ?? 0,
            'bytes'      => $result['bytes']      ?? 0,
            'method'     => $result['method']     ?? 'php',
        ]);
    } catch (Throwable $e) {
        error_log('Crabkidz backup restore failed: ' . $e->getMessage());
        @unlink($safetyFile);
        echo json_encode(['ok' => false, 'message' => 'Restore failed: ' . $e->getMessage()]);
    }
    exit;
}

http_response_code(400);
echo json_encode(['ok' => false, 'message' => 'Unknown action.']);