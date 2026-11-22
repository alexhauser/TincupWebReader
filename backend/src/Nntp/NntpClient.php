<?php
declare(strict_types=1);

namespace Tincup\Nntp;

/**
 * Minimal NNTP client (RFC 3977, RFC 4642 STARTTLS, RFC 4643 AUTHINFO USER/PASS).
 *
 * Only the commands a newsreader needs are implemented. All data is handled as raw bytes;
 * charset decoding is the job of the Mime layer.
 */
class NntpClient
{
    /** Response codes that are followed by multi-line data (for the commands we use). */
    private const MULTILINE_CODES = [100, 101, 215, 220, 221, 222, 224, 225, 230, 231];

    /** Default overview format (RFC 3977 section 8.4). */
    public const DEFAULT_OVERVIEW_FMT = ['Subject:', 'From:', 'Date:', 'Message-ID:', 'References:', ':bytes', ':lines'];

    /** @var resource|null */
    private $socket = null;
    private ?array $overviewFmt = null;
    private ?array $capabilities = null;
    private bool $postingAllowed = false;
    private ?string $currentGroup = null;

    public function __construct(private readonly ServerConfig $config)
    {
    }

    public function __destruct()
    {
        $this->disconnect();
    }

    public function isConnected(): bool
    {
        return is_resource($this->socket) && !feof($this->socket);
    }

    public function connect(): void
    {
        if ($this->isConnected()) {
            return;
        }
        $c = $this->config;
        $context = stream_context_create(['ssl' => [
            'verify_peer' => !$c->trustAllCerts,
            'verify_peer_name' => !$c->trustAllCerts,
            'allow_self_signed' => $c->trustAllCerts,
            'peer_name' => $c->host,
            'SNI_enabled' => true,
        ]]);
        $scheme = $c->security === ServerConfig::SECURITY_TLS ? 'tls' : 'tcp';
        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client(
            sprintf('%s://%s:%d', $scheme, $c->host, $c->port),
            $errno,
            $errstr,
            $c->timeout,
            STREAM_CLIENT_CONNECT,
            $context
        );
        if ($socket === false) {
            throw new NntpException(sprintf('Unable to connect to %s:%d: %s', $c->host, $c->port, $errstr ?: 'unknown error'));
        }
        stream_set_timeout($socket, $c->timeout);
        $this->socket = $socket;
        $this->currentGroup = null;

        $greeting = $this->readStatus();
        if ($greeting->code !== 200 && $greeting->code !== 201) {
            $this->disconnect();
            throw new NntpException('Server refused connection: ' . $greeting->code . ' ' . $greeting->text, $greeting->code);
        }
        $this->postingAllowed = $greeting->code === 200;

        if ($c->security === ServerConfig::SECURITY_STARTTLS) {
            $r = $this->command('STARTTLS');
            if ($r->code !== 382) {
                $this->disconnect();
                throw new NntpException('STARTTLS not supported by server: ' . $r->code . ' ' . $r->text, $r->code);
            }
            // The socket was created with $context, so its ssl options apply to the upgrade.
            $ok = @stream_socket_enable_crypto($this->socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
            if ($ok !== true) {
                $this->disconnect();
                throw new NntpException('TLS negotiation failed');
            }
        }

        // MODE READER must come before authentication on mode-switching servers (RFC 4643 2.2).
        $mode = $this->command('MODE READER');
        if ($mode->code === 200) {
            $this->postingAllowed = true;
        } elseif ($mode->code === 201) {
            $this->postingAllowed = false;
        }

        if ($c->username !== null && $c->username !== '') {
            $this->authenticate();
        }
    }

    public function disconnect(): void
    {
        if (is_resource($this->socket)) {
            @fwrite($this->socket, "QUIT\r\n");
            @fclose($this->socket);
        }
        $this->socket = null;
        $this->currentGroup = null;
    }

    public function isPostingAllowed(): bool
    {
        return $this->postingAllowed;
    }

    private function authenticate(): void
    {
        $r = $this->command('AUTHINFO USER ' . $this->config->username);
        if ($r->code === 381) {
            $r = $this->command('AUTHINFO PASS ' . ($this->config->password ?? ''));
        }
        if ($r->code !== 281) {
            throw new NntpException('Authentication failed: ' . $r->code . ' ' . $r->text, $r->code);
        }
        $this->capabilities = null;
        $this->overviewFmt = null;
    }

    /**
     * Sends a command and reads the response. Multi-line data is read automatically when the
     * response code indicates it.
     */
    public function command(string $command): Response
    {
        $this->ensureConnected();
        $this->writeRaw($command . "\r\n");
        $status = $this->readStatus();
        if ($status->code === 480 && $this->config->username) {
            // Server wants authentication for this command - authenticate lazily and retry once.
            $this->authenticate();
            $this->writeRaw($command . "\r\n");
            $status = $this->readStatus();
        }
        $isListGroup = stripos($command, 'LISTGROUP') === 0;
        if (in_array($status->code, self::MULTILINE_CODES, true) || ($isListGroup && $status->code === 211)) {
            return new Response($status->code, $status->text, $this->readMultiLine());
        }
        return $status;
    }

    /** @return array<string, string[]> capability label => arguments */
    public function capabilities(): array
    {
        if ($this->capabilities === null) {
            $r = $this->command('CAPABILITIES');
            $caps = [];
            if ($r->code === 101) {
                foreach ($r->lines as $line) {
                    $parts = preg_split('/\s+/', trim($line));
                    if ($parts && $parts[0] !== '') {
                        $caps[strtoupper(array_shift($parts))] = $parts;
                    }
                }
            }
            $this->capabilities = $caps;
        }
        return $this->capabilities;
    }

    /**
     * LIST ACTIVE.
     * @return iterable<array{name:string, high:int, low:int, status:string}>
     */
    public function listActive(?string $wildmat = null): iterable
    {
        $r = $this->command($wildmat === null ? 'LIST' : 'LIST ACTIVE ' . $wildmat);
        if ($r->code !== 215) {
            throw new NntpException('LIST failed: ' . $r->code . ' ' . $r->text, $r->code);
        }
        foreach ($r->lines as $line) {
            $p = preg_split('/\s+/', trim($line));
            if (count($p) < 4) {
                continue;
            }
            yield ['name' => $p[0], 'high' => (int)$p[1], 'low' => (int)$p[2], 'status' => $p[3]];
        }
    }

    /** LIST NEWSGROUPS - descriptions. @return array<string,string> */
    public function listDescriptions(string $wildmat): array
    {
        $r = $this->command('LIST NEWSGROUPS ' . $wildmat);
        $out = [];
        if ($r->code === 215) {
            foreach ($r->lines as $line) {
                $parts = preg_split('/\s+/', $line, 2);
                if (count($parts) === 2) {
                    $out[$parts[0]] = trim($parts[1]);
                }
            }
        }
        return $out;
    }

    /** @return array{count:int, low:int, high:int, name:string} */
    public function group(string $name): array
    {
        $r = $this->command('GROUP ' . $name);
        if ($r->code !== 211) {
            throw new NntpException(sprintf('GROUP %s failed: %d %s', $name, $r->code, $r->text), $r->code);
        }
        $p = preg_split('/\s+/', trim($r->text));
        $this->currentGroup = $name;
        return ['count' => (int)($p[0] ?? 0), 'low' => (int)($p[1] ?? 0), 'high' => (int)($p[2] ?? 0), 'name' => $p[3] ?? $name];
    }

    /** @return string[] overview field names, e.g. ['Subject:', 'From:', ..., 'Xref:full'] */
    public function overviewFormat(): array
    {
        if ($this->overviewFmt === null) {
            $fmt = self::DEFAULT_OVERVIEW_FMT;
            try {
                $r = $this->command('LIST OVERVIEW.FMT');
                if ($r->code === 215 && $r->lines) {
                    $fields = [];
                    foreach ($r->lines as $line) {
                        $line = trim($line);
                        if ($line === '') {
                            continue;
                        }
                        // Older servers list "Bytes:" / "Lines:" instead of ":bytes" / ":lines".
                        $lower = strtolower($line);
                        if ($lower === 'bytes:') {
                            $line = ':bytes';
                        } elseif ($lower === 'lines:') {
                            $line = ':lines';
                        }
                        $fields[] = $line;
                    }
                    if (count($fields) >= 5) {
                        $fmt = $fields;
                    }
                }
            } catch (NntpException) {
                // Keep defaults.
            }
            $this->overviewFmt = $fmt;
        }
        return $this->overviewFmt;
    }

    /**
     * OVER (falls back to XOVER). Requires a selected group.
     * @return array<int, array{number:int, subject:string, from:string, date:string, message_id:string, references:string, bytes:int, lines:int, xref:string}>
     */
    public function over(int $low, int $high): array
    {
        $range = $low . '-' . $high;
        $r = $this->command('OVER ' . $range);
        if ($r->code !== 224) {
            $r2 = $this->command('XOVER ' . $range);
            if ($r2->code === 224) {
                $r = $r2;
            } elseif ($r->code === 423 || $r2->code === 423 || $r->code === 420) {
                return []; // No articles in that range
            } else {
                throw new NntpException('OVER failed: ' . $r->code . ' ' . $r->text, $r->code);
            }
        }
        return self::parseOverview($r->lines ?? [], $this->overviewFormat());
    }

    /**
     * @param string[] $lines
     * @param string[] $fmt
     */
    public static function parseOverview(array $lines, array $fmt): array
    {
        $map = [];
        foreach ($fmt as $i => $field) {
            $key = strtolower(rtrim(preg_replace('/:full$/i', '', $field), ':'));
            $key = ltrim($key, ':');
            $map[$i + 1] = $key; // index 0 is the article number
        }
        $out = [];
        foreach ($lines as $line) {
            $cols = explode("\t", $line);
            if (count($cols) < 5 || !ctype_digit($cols[0])) {
                continue;
            }
            $row = ['number' => (int)$cols[0], 'subject' => '', 'from' => '', 'date' => '', 'message-id' => '',
                'references' => '', 'bytes' => 0, 'lines' => 0, 'xref' => ''];
            foreach ($map as $idx => $key) {
                if (!isset($cols[$idx])) {
                    continue;
                }
                $val = $cols[$idx];
                if ($key === 'xref' && stripos($val, 'xref:') === 0) {
                    $val = trim(substr($val, 5));
                }
                if ($key === 'bytes' || $key === 'lines') {
                    $row[$key] = (int)$val;
                } elseif (array_key_exists($key, $row)) {
                    $row[$key] = $val;
                }
            }
            $row['message_id'] = trim($row['message-id']);
            unset($row['message-id']);
            if ($row['message_id'] === '') {
                continue;
            }
            $out[] = $row;
        }
        return $out;
    }

    /** Returns the raw header block of an article (CRLF separated) or null if it does not exist. */
    public function head(string $messageIdOrNumber): ?string
    {
        $r = $this->command('HEAD ' . $messageIdOrNumber);
        if ($r->code === 221) {
            return $r->body();
        }
        if ($r->code === 430 || $r->code === 423) {
            return null;
        }
        throw new NntpException('HEAD failed: ' . $r->code . ' ' . $r->text, $r->code);
    }

    /** Returns the full raw article (headers + CRLF + body) or null if it does not exist. */
    public function article(string $messageIdOrNumber): ?string
    {
        $r = $this->command('ARTICLE ' . $messageIdOrNumber);
        if ($r->code === 220) {
            return $r->body();
        }
        if ($r->code === 430 || $r->code === 423) {
            return null;
        }
        throw new NntpException('ARTICLE failed: ' . $r->code . ' ' . $r->text, $r->code);
    }

    /** Posts a fully serialized article (CRLF line endings). Returns the server's response text. */
    public function post(string $rawArticle): string
    {
        $r = $this->command('POST');
        if ($r->code !== 340) {
            throw new NntpException('Posting not allowed: ' . $r->code . ' ' . $r->text, $r->code);
        }
        $this->writeRaw(self::dotStuff($rawArticle) . ".\r\n");
        $result = $this->readStatus();
        if ($result->code !== 240) {
            throw new NntpException('Posting failed: ' . $result->code . ' ' . $result->text, $result->code);
        }
        return $result->text;
    }

    public static function dotStuff(string $raw): string
    {
        $raw = preg_replace("/\r?\n/", "\r\n", $raw);
        if (!str_ends_with($raw, "\r\n")) {
            $raw .= "\r\n";
        }
        $lines = explode("\r\n", substr($raw, 0, -2));
        foreach ($lines as &$line) {
            if (str_starts_with($line, '.')) {
                $line = '.' . $line;
            }
        }
        return implode("\r\n", $lines) . "\r\n";
    }

    private function ensureConnected(): void
    {
        if (!$this->isConnected()) {
            $this->connect();
        }
    }

    private function writeRaw(string $data): void
    {
        $len = strlen($data);
        $written = 0;
        while ($written < $len) {
            $n = @fwrite($this->socket, substr($data, $written));
            if ($n === false || $n === 0) {
                $this->socket = null;
                throw new NntpException('Connection lost while writing');
            }
            $written += $n;
        }
    }

    private function readLine(): string
    {
        $line = fgets($this->socket);
        if ($line === false) {
            $meta = stream_get_meta_data($this->socket);
            $this->disconnect();
            throw new NntpException(!empty($meta['timed_out']) ? 'Timeout while reading from server' : 'Connection closed by server');
        }
        return $line;
    }

    private function readStatus(): Response
    {
        $line = rtrim($this->readLine(), "\r\n");
        if (!preg_match('/^(\d{3})\s?(.*)$/s', $line, $m)) {
            throw new NntpException('Invalid response from server: ' . substr($line, 0, 200));
        }
        return new Response((int)$m[1], $m[2]);
    }

    /** @return string[] */
    private function readMultiLine(): array
    {
        $lines = [];
        while (true) {
            $line = $this->readLine();
            // Strip line terminator (tolerate bare LF)
            if (str_ends_with($line, "\r\n")) {
                $line = substr($line, 0, -2);
            } elseif (str_ends_with($line, "\n")) {
                $line = substr($line, 0, -1);
            }
            if ($line === '.') {
                break;
            }
            if (str_starts_with($line, '..')) {
                $line = substr($line, 1);
            }
            $lines[] = $line;
        }
        return $lines;
    }
}
