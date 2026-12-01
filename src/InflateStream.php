<?php

declare(strict_types=1);

namespace GuzzleHttp\Psr7;

use GuzzleHttp\Psr7\Exception\TimeoutException;
use Psr\Http\Message\StreamInterface;

/**
 * Uses PHP's zlib inflate functions to inflate zlib (HTTP deflate, RFC1950) or
 * gzipped (RFC1952) content.
 *
 * This stream decorator reads the compressed source stream directly and feeds
 * the raw bytes into an inflate context, buffering the decompressed output.
 *
 * @see https://datatracker.ietf.org/doc/html/rfc1950
 * @see https://datatracker.ietf.org/doc/html/rfc1952
 */
final class InflateStream implements StreamInterface
{
    use NonSerializableStreamTrait;

    private const READ_LENGTH = 8192;

    /** @var resource|null */
    private $resource;

    /** @var \InflateContext|null */
    private $inflate;

    private ?StreamInterface $source;

    private string $rawBuffer = '';

    private string $buffer = '';

    private bool $eof = false;

    private int $tellPos = 0;

    public function __construct(StreamInterface $stream)
    {
        $this->source = $stream;
    }

    public function read(int $length): string
    {
        if ($length < 0) {
            throw new \RuntimeException('Length parameter cannot be negative');
        }

        if ($length === 0 || $this->source === null) {
            return '';
        }

        while ($this->buffer === '' && !$this->eof) {
            if ($this->rawBuffer === '') {
                $chunk = $this->readRawChunk();
                if ($chunk === '') {
                    $this->eof = true;

                    break;
                }
                $this->rawBuffer = $chunk;
            }

            $inflate = $this->inflate;
            if ($inflate === null) {
                if (strlen($this->rawBuffer) < 2) {
                    // The first two bytes determine whether the payload is a gzip or a zlib stream.
                    $chunk = $this->readRawChunk();
                    if ($chunk === '') {
                        $this->eof = true;
                        $this->rawBuffer = '';

                        break;
                    }
                    $this->rawBuffer .= $chunk;
                    if (strlen($this->rawBuffer) < 2) {
                        $this->eof = true;
                        $this->rawBuffer = '';

                        break;
                    }
                }
                $inflate = $this->createInflater($this->rawBuffer);
                $this->inflate = $inflate;
            }

            $readBefore = inflate_get_read_len($inflate);
            $output = inflate_add($inflate, $this->rawBuffer);
            if ($output === false) {
                throw new \RuntimeException('Unable to read from stream');
            }
            $this->rawBuffer = substr($this->rawBuffer, inflate_get_read_len($inflate) - $readBefore);
            $this->buffer .= $output;
            if (inflate_get_status($inflate) === ZLIB_STREAM_END) {
                $this->eof = true;
                $this->rawBuffer = '';
            }
        }

        if ($this->buffer === '') {
            return '';
        }

        $data = substr($this->buffer, 0, $length);
        $this->buffer = substr($this->buffer, $length);
        $this->tellPos += strlen($data);

        return $data;
    }

    public function eof(): bool
    {
        if ($this->buffer !== '') {
            return false;
        }

        return $this->eof
            || ($this->rawBuffer === '' && $this->source !== null && $this->source->eof());
    }

    public function tell(): int
    {
        return $this->tellPos;
    }

    public function isSeekable(): bool
    {
        return $this->source !== null && $this->source->isSeekable();
    }

    public function rewind(): void
    {
        $this->seek(0);
    }

    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        if ($this->source === null) {
            throw new \RuntimeException('Stream is detached');
        }
        if (!$this->source->isSeekable()) {
            throw new \RuntimeException('Stream is not seekable');
        }
        if ($whence !== SEEK_SET || $offset !== 0) {
            throw new \RuntimeException('Unable to seek to stream position '
                .$offset.' with whence '.var_export($whence, true));
        }

        $this->source->seek(0);
        $this->inflate = null;
        $this->rawBuffer = '';
        $this->buffer = '';
        $this->eof = false;
        $this->tellPos = 0;
    }

    public function isWritable(): bool
    {
        return $this->source !== null && $this->source->isWritable();
    }

    public function write(string $string): int
    {
        if ($this->source === null) {
            throw new \RuntimeException('Stream is detached');
        }
        if (!$this->source->isWritable()) {
            throw new \RuntimeException('Cannot write to a non-writable stream');
        }

        return $this->source->write($string);
    }

    public function isReadable(): bool
    {
        return $this->source !== null && $this->source->isReadable();
    }

    public function getSize(): ?int
    {
        return null;
    }

    public function getContents(): string
    {
        return Utils::copyToString($this);
    }

    public function __toString(): string
    {
        if ($this->isSeekable()) {
            $this->seek(0);
        }

        return $this->getContents();
    }

    public function getMetadata(?string $key = null)
    {
        if ($this->source === null) {
            return $key === null ? [] : null;
        }

        return $this->source->getMetadata($key);
    }

    public function close(): void
    {
        $source = $this->source;
        $this->source = null;
        $this->inflate = null;
        $this->rawBuffer = '';
        $this->buffer = '';
        $this->eof = true;

        $exception = null;

        if ($this->resource !== null) {
            try {
                fclose($this->resource);
            } catch (\Throwable $e) {
                $exception = $e;
            }
            $this->resource = null;
        }

        if ($source !== null) {
            try {
                $source->close();
            } catch (\Throwable $e) {
                if ($exception === null) {
                    $exception = $e;
                }
            }
        }

        if ($exception !== null) {
            throw $exception;
        }
    }

    public function detach()
    {
        $resource = $this->resource;
        if ($resource === null && $this->source !== null) {
            $resource = StreamWrapper::getResource($this->source);
        }
        $this->resource = null;
        $this->source = null;
        $this->inflate = null;
        $this->rawBuffer = '';
        $this->buffer = '';
        $this->eof = true;

        return $resource;
    }

    private function createInflater(string $raw): \InflateContext
    {
        $encoding = (ord($raw[0]) === 0x1f && ord($raw[1]) === 0x8b)
            ? ZLIB_ENCODING_GZIP
            : ZLIB_ENCODING_DEFLATE;
        $inflate = inflate_init($encoding);
        if ($inflate === false) {
            throw new \RuntimeException('Unable to read from stream');
        }

        return $inflate;
    }

    private function readRawChunk(): string
    {
        $source = $this->source;
        if ($source === null) {
            throw new \RuntimeException('Stream is detached');
        }

        try {
            $chunk = $source->read(self::READ_LENGTH);
        } catch (TimeoutException $e) {
            throw new TimeoutException('Unable to read from stream: timed out', 0, $e);
        } catch (\RuntimeException $e) {
            if (StreamTimeout::isReadTimedOut($source)) {
                throw new TimeoutException('Unable to read from stream: timed out', 0, $e);
            }

            throw new \RuntimeException('Unable to read from stream', 0, $e);
        }

        if ($chunk === '' && StreamTimeout::isReadTimedOut($source)) {
            throw new TimeoutException('Unable to read from stream: timed out');
        }

        return $chunk;
    }
}
