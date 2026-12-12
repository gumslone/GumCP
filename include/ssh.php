<?php
declare(strict_types=1);

// ── SSH helper ────────────────────────────────────────────────────────────────
// Connects, authenticates, runs $cmd, captures stdout+stderr, disconnects.
// Returns ['success'=>true,'output'=>string,'exit'=>int|null] or
// ['success'=>false,'error'=>string].
//
// 'success' means the command RAN — not that it succeeded. Many callers rely on
// that (systemctl is-active, grep and friends exit non-zero as a normal answer),
// so a non-zero exit is reported in 'exit' and each caller decides. Callers that
// change state (crontab, writes) must check it: without it, a refused command
// looked exactly like a successful one.
function ssh_run(string $cmd, bool $capture = true): array {
    if (!function_exists('ssh2_connect')) {
        return ['success' => false, 'error' => 'php-ssh2 extension is not installed'];
    }

    $conn = null;
    try {
        $conn = @ssh2_connect('localhost', (int)SSH_PORT);
        if ($conn === false) {
            throw new Exception('Could not connect to SSH on port ' . SSH_PORT);
        }
        if (!@ssh2_auth_password($conn, SSH_USER, SSH_PASS)) {
            throw new Exception('SSH authentication failed — check SSH_USER / SSH_PASS in config.php');
        }

        // Append the exit status as a marker on stdout. Braces plus newlines keep
        // the original command intact even when it ends in '&' or a comment.
        $marker = '__GUMCP_EXIT_' . bin2hex(random_bytes(4));
        $stream = ssh2_exec($conn, "{ " . $cmd . "\n}\nprintf '\\n" . $marker . ":%d' \"$?\"");
        if ($stream === false) {
            throw new Exception('ssh2_exec failed');
        }

        $output = '';
        $exit   = null;
        if ($capture) {
            stream_set_blocking($stream, true);
            $stdout = ssh2_fetch_stream($stream, SSH2_STREAM_STDIO);
            $stderr = ssh2_fetch_stream($stream, SSH2_STREAM_STDERR);
            $out_s  = (string)stream_get_contents($stdout);
            $err_s  = (string)stream_get_contents($stderr);
            $exit = null;
            if (preg_match('/\n?' . $marker . ':(\d+)\s*$/', $out_s, $m, PREG_OFFSET_CAPTURE)) {
                $exit  = (int)$m[1][0];
                $out_s = substr($out_s, 0, $m[0][1]);
            }
            fclose($stdout);
            fclose($stderr);
            $output = trim($out_s . ($err_s !== '' ? "\n[stderr]\n" . $err_s : ''));
        }

        @ssh2_exec($conn, 'exit');
        return ['success' => true, 'output' => $output, 'exit' => $exit];

    } catch (Exception $e) {
        return ['success' => false, 'error' => $e->getMessage()];
    } finally {
        unset($conn);
    }
}
