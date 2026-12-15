<?php

namespace Elcreator\aMount\Drivers\Adapters;

use Closure;
use Elcreator\aMount\Drivers\GoogleDriveDriver;
use Google\Service\Exception as GoogleException;
use League\Flysystem\FileAttributes;
use League\Flysystem\UnableToListContents;
use League\Flysystem\UnableToReadFile;
use Masbug\Flysystem\GoogleDriveAdapter;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

/**
 * The Google Drive adapter, with refusals said out loud and Google's own documents exported.
 *
 * The parent downloads over a bare socket without looking at the HTTP status or the transfer
 * encoding. For a file the size check catches that; an exported document has no size to check,
 * so it goes through the API client instead.
 */
class GoogleDriveFiles extends GoogleDriveAdapter
{
    private const NATIVE = 'application/vnd.google-apps.';

    public function __construct(private GoogleDriveService $drive, ?string $root = null, array $options = [])
    {
        $this->answered(fn () => parent::__construct($drive, $root, $options));
    }

    public function fileExists(string $path): bool
    {
        return $this->answered(fn () => parent::fileExists($path));
    }

    public function directoryExists(string $path): bool
    {
        return $this->answered(fn () => parent::directoryExists($path));
    }

    public function fileSize(string $path): FileAttributes
    {
        return $this->answered(fn () => parent::fileSize($path));
    }

    public function lastModified(string $path): FileAttributes
    {
        return $this->answered(fn () => parent::lastModified($path));
    }

    public function mimeType(string $path): FileAttributes
    {
        return $this->answered(fn () => parent::mimeType($path));
    }

    public function listContents(string $directory, bool $recursive): iterable
    {
        try {
            yield from $this->answered(fn () => iterator_to_array(parent::listContents($directory, $recursive), false));
        } catch (UnableToReadFile) {
            return; // no such folder
        } catch (Throwable $e) {
            throw UnableToListContents::atLocation($directory, $recursive, $e);
        }
    }

    public function readStream(string $location)
    {
        $file = $this->mimeType($location);
        $mime = (string) $file->mimeType();

        if (!str_starts_with($mime, self::NATIVE)) {
            return $this->answered(fn () => parent::readStream($location));
        }

        if (!isset(GoogleDriveDriver::EXPORTS[$mime])) {
            throw UnableToReadFile::fromLocation($location, 'Google has no file form of this item (' . substr($mime, strlen(self::NATIVE)) . ').');
        }

        try {
            $response = $this->drive->files->export((string) $file->extraMetadata()['id'], GoogleDriveDriver::EXPORTS[$mime][1], ['alt' => 'media']);
        } catch (GoogleException $e) {
            throw UnableToReadFile::fromLocation($location, self::reason($e));
        }

        if (!$response instanceof ResponseInterface) {
            throw UnableToReadFile::fromLocation($location, 'Google returned no document.');
        }

        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, (string) $response->getBody());
        rewind($stream);

        return $stream;
    }

    /** Run one parent call and fail when the API refused any part of it, whatever the parent made of that. */
    private function answered(Closure $call): mixed
    {
        $this->drive->refused = null;
        $failed = null;
        $result = null;

        try {
            $result = $call();
        } catch (Throwable $e) {
            $failed = $e;
        }

        if (($refused = $this->drive->refused) !== null) {
            $this->drive->refused = null;
            $this->clearCache(); // what was refused is remembered there as missing

            throw new RuntimeException('Google Drive refused: ' . ($refused instanceof GoogleException ? self::reason($refused) : $refused->getMessage()));
        }

        return $failed !== null ? throw $failed : $result;
    }

    /** The API's exceptions carry the whole JSON answer as their message. */
    private static function reason(GoogleException $e): string
    {
        return (string) ($e->getErrors()[0]['message'] ?? '') ?: 'HTTP ' . $e->getCode();
    }
}
