<?php

declare(strict_types=1);

/** Connecting failed, the connection broke, or vcontrold did not answer in time. */
class OilBurnerConnectionException extends RuntimeException
{
}

/** vcontrold answered, but the first command failed: the heating itself does not respond. */
class OilBurnerNoAnswerException extends RuntimeException
{
}

/**
 * Minimal READ-ONLY client for the vcontrold text protocol over TCP.
 *
 * Only commands that start with "get" are ever sent. Everything else is rejected
 * before it reaches the socket, so this client cannot change heating settings.
 */
class OilBurnerVcontrolClient
{
    public const PROMPT = 'vctrld>';

    private string $host;
    private int $port;
    private float $connectTimeout;
    private float $readTimeout;

    public function __construct(string $host, int $port, float $connectTimeout = 3.0, float $readTimeout = 12.0)
    {
        $this->host = $host;
        $this->port = $port;
        $this->connectTimeout = $connectTimeout;
        $this->readTimeout = $readTimeout;
    }

    /** True for names like "getTempA", false for "setTempA", "get" or anything with odd characters. */
    public static function IsReadOnlyCommand(string $command): bool
    {
        return preg_match('/^get[A-Za-z0-9_]{1,60}$/', $command) === 1;
    }

    /**
     * Sends the commands one after another over a single connection.
     *
     * @param string[] $commands names of get commands
     * @param float $budgetSeconds stop asking once this much time has passed (0 = no limit)
     * @return array<string, array{ok: bool, text: string, skipped: bool}>
     */
    public function Query(array $commands, float $budgetSeconds = 0.0): array
    {
        foreach ($commands as $command) {
            if (!is_string($command) || !self::IsReadOnlyCommand($command)) {
                throw new InvalidArgumentException('Only read-only get commands are allowed');
            }
        }

        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client(
            'tcp://' . $this->host . ':' . $this->port,
            $errno,
            $errstr,
            $this->connectTimeout
        );
        if ($socket === false) {
            throw new OilBurnerConnectionException(sprintf('Cannot connect to %s:%d (%s)', $this->host, $this->port, $errstr));
        }

        $started = microtime(true);
        $results = [];
        try {
            stream_set_blocking($socket, false);
            $this->ReadUntilPrompt($socket); // greeting

            foreach ($commands as $index => $command) {
                if ($budgetSeconds > 0 && (microtime(true) - $started) > $budgetSeconds) {
                    $results[$command] = ['ok' => false, 'text' => 'skipped (time budget)', 'skipped' => true];
                    continue;
                }

                $this->Write($socket, $command . "\n");
                $text = $this->ReadUntilPrompt($socket);

                if (strncmp($text, 'ERR', 3) === 0) {
                    $results[$command] = ['ok' => false, 'text' => $text, 'skipped' => false];
                    continue;
                }
                $results[$command] = ['ok' => true, 'text' => $text, 'skipped' => false];
            }

            @fwrite($socket, "quit\n");
        } finally {
            @fclose($socket);
        }

        return $results;
    }

    private function Write($socket, string $data): void
    {
        $written = 0;
        $length = strlen($data);
        $deadline = microtime(true) + $this->readTimeout;
        while ($written < $length) {
            $n = @fwrite($socket, substr($data, $written));
            if ($n === false || ($n === 0 && microtime(true) > $deadline)) {
                throw new OilBurnerConnectionException('Cannot send to vcontrold');
            }
            if ($n === 0) {
                usleep(10000);
            }
            $written += (int) $n;
        }
    }

    /** Reads until the "vctrld>" prompt and returns everything before it, trimmed. */
    private function ReadUntilPrompt($socket): string
    {
        $buffer = '';
        $deadline = microtime(true) + $this->readTimeout;
        $promptLength = strlen(self::PROMPT);

        while (true) {
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                throw new OilBurnerConnectionException('vcontrold did not answer in time');
            }

            $read = [$socket];
            $write = null;
            $except = null;
            $seconds = (int) floor($remaining);
            $micro = (int) (($remaining - $seconds) * 1000000);
            $ready = @stream_select($read, $write, $except, $seconds, $micro);
            if ($ready === false) {
                throw new OilBurnerConnectionException('Connection to vcontrold failed');
            }
            if ($ready === 0) {
                continue;
            }

            $chunk = @fread($socket, 8192);
            if ($chunk === false || ($chunk === '' && feof($socket))) {
                throw new OilBurnerConnectionException('vcontrold closed the connection');
            }
            $buffer .= $chunk;

            if (strlen($buffer) >= $promptLength && substr($buffer, -$promptLength) === self::PROMPT) {
                return trim(substr($buffer, 0, -$promptLength));
            }
        }
    }
}
