<?php

declare(strict_types=1);

namespace Garden\Tests;

/** The application behind a real web server, with a chosen list of pages served by the new code. */
final class Site
{
    /** @var resource */
    private $process;
    private \CurlHandle $curl;

    private readonly int $port;

    public function __construct(string $newPages)
    {
        // A free port from the system, so several test runs can share a machine.
        $free = stream_socket_server('tcp://127.0.0.1:0') ?: throw new \RuntimeException('No free port');
        $port = $this->port = (int) substr((string) strrchr((string) stream_socket_get_name($free, false), ':'), 1);
        fclose($free);
        $process = proc_open(
            // Whether PHP can still answer 500 after an error in the middle of a page depends on these two, so they must
            // not depend on the machine. These are the values of php.ini-production.
            [PHP_BINARY, '-d', 'display_errors=0', '-d', 'output_buffering=4096', '-S', "127.0.0.1:$port", __DIR__ . '/../public/index.php'],
            [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
            $pipes,
            env_vars: ['NEW_PAGES' => $newPages] + getenv(),
        );
        if (!is_resource($process)) {
            throw new \RuntimeException('PHP web server did not start');
        }
        $this->process = $process;
        $this->curl = curl_init();
        for ($i = 0; $i < 100; ++$i) {
            if (@fsockopen('127.0.0.1', $port) !== false) {
                return;
            }
            usleep(20_000);
        }
        throw new \RuntimeException("Nothing answers on port $port");
    }

    public function __destruct()
    {
        proc_terminate($this->process);
        proc_close($this->process);
    }

    /** @param array<string, string> $query */
    public function get(string $page, array $query = []): Answer
    {
        return $this->send($page . '?' . http_build_query($query), null);
    }

    /** @param array<string, string> $form */
    public function post(string $page, array $form): Answer
    {
        return $this->send($page, http_build_query($form));
    }

    private function send(string $path, ?string $body): Answer
    {
        curl_reset($this->curl);
        curl_setopt_array($this->curl, [
            CURLOPT_URL => "http://127.0.0.1:{$this->port}/$path",
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_PROXY => '',
            CURLOPT_TIMEOUT => 10,
        ] + ($body === null ? [] : [CURLOPT_POSTFIELDS => $body]));
        $html = curl_exec($this->curl);
        if (!is_string($html)) {
            throw new \RuntimeException(curl_error($this->curl));
        }

        return new Answer(curl_getinfo($this->curl, CURLINFO_RESPONSE_CODE), $html);
    }
}
