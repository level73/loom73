<?php

declare(strict_types=1);

namespace Loom73\Tests\Integration\Yarn;

use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * Verifies real HTTP responses through a disposable loopback PHP server.
 * The fixture loads AssetDelivery directly, without sessions or a database.
 */
final class AssetDeliveryTest extends TestCase
{
    private const string CONTENT = "Loom73 delivery fixture.\n";

    private string $directory;
    private string $baseUrl;
    private mixed $process = null;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir()
            . DIRECTORY_SEPARATOR . 'loom73-delivery-' . bin2hex(random_bytes(8));

        try {
            if (!mkdir($this->directory, 0700)):
                self::fail('Unable to create the delivery fixture directory.');
            endif;

            if (
                file_put_contents($this->directory . '/sample.txt', self::CONTENT)
                !== strlen(self::CONTENT)
            ):
                self::fail('Unable to write the delivery fixture.');
            endif;

            $socket = stream_socket_server('tcp://127.0.0.1:0', $code, $error);

            if ($socket === false):
                self::fail("Unable to reserve a local port: {$error}");
            endif;

            $address = stream_socket_get_name($socket, false);
            fclose($socket);
            $this->baseUrl = 'http://' . $address;

            $environment = getenv();
            $environment['LOOM73_TEST_STORAGE'] = $this->directory;
            $log = $this->directory . '/server.log';

            $this->process = proc_open(
                [
                    PHP_BINARY,
                    '-n',
                    '-S',
                    $address,
                    ROOT_DIR . '/tests/Fixtures/Yarn/deliver.php',
                ],
                [
                    0 => ['pipe', 'r'],
                    1 => ['file', $log, 'a'],
                    2 => ['file', $log, 'a'],
                ],
                $pipes,
                ROOT_DIR,
                $environment
            );

            if (!is_resource($this->process)):
                self::fail('Unable to start the delivery fixture server.');
            endif;

            fclose($pipes[0]);

            for ($attempt = 0; $attempt < 50; $attempt++):
                $client = @stream_socket_client(
                    'tcp://' . $address,
                    $code,
                    $error,
                    0.1
                );

                if (is_resource($client)):
                    fclose($client);
                    return;
                endif;

                if (!proc_get_status($this->process)['running']):
                    break;
                endif;

                usleep(100_000);
            endfor;

            self::fail(
                'Delivery server did not start: ' . file_get_contents($log)
            );
        } catch (Throwable $error) {
            $this->cleanup();
            throw $error;
        }
    }

    protected function tearDown(): void
    {
        $this->cleanup();
    }

    public function testInlineStreamsTheFileWithExpectedHeaders(): void
    {
        $response = $this->request('/inline');

        self::assertSame(200, $response['status']);
        self::assertSame(self::CONTENT, $response['body']);
        self::assertStringStartsWith(
            'text/plain',
            $response['headers']['content-type']
        );
        self::assertSame(
            (string) strlen(self::CONTENT),
            $response['headers']['content-length']
        );
        self::assertSame(
            'inline; filename="notes.txt"',
            $response['headers']['content-disposition']
        );
        self::assertSame(
            'nosniff',
            $response['headers']['x-content-type-options']
        );
    }

    public function testDownloadStreamsTheFileAsAnAttachment(): void
    {
        $response = $this->request('/download');

        self::assertSame(200, $response['status']);
        self::assertSame(self::CONTENT, $response['body']);
        self::assertSame(
            'attachment; filename="notes.txt"',
            $response['headers']['content-disposition']
        );
    }

    public function testMissingFileReturns404WithoutContent(): void
    {
        $response = $this->request('/missing');

        self::assertSame(404, $response['status']);
        self::assertSame('', $response['body']);
    }

    private function request(string $path): array
    {
        $context = stream_context_create([
            'http' => [
                'ignore_errors' => true,
                'follow_location' => 0,
                'timeout' => 5,
            ],
        ]);
        $stream = fopen($this->baseUrl . $path, 'rb', false, $context);

        if ($stream === false):
            self::fail('Unable to request the delivery fixture.');
        endif;

        $metadata = stream_get_meta_data($stream);
        $body = stream_get_contents($stream);
        fclose($stream);

        $lines = $metadata['wrapper_data'];
        preg_match('/^HTTP\/\S+\s+(\d{3})/', $lines[0], $matches);
        $headers = [];

        foreach (array_slice($lines, 1) as $line):
            if (str_contains($line, ':')):
                [$name, $value] = explode(':', $line, 2);
                $headers[strtolower($name)] = trim($value);
            endif;
        endforeach;

        return [
            'status' => (int) ($matches[1] ?? 0),
            'headers' => $headers,
            'body' => $body,
        ];
    }

    private function cleanup(): void
    {
        if (is_resource($this->process)):
            proc_terminate($this->process);
            proc_close($this->process);
            $this->process = null;
        endif;

        if (isset($this->directory) && is_dir($this->directory)):
            foreach (['sample.txt', 'server.log'] as $name):
                $path = $this->directory . '/' . $name;

                if (is_file($path)):
                    unlink($path);
                endif;
            endforeach;

            rmdir($this->directory);
        endif;
    }
}