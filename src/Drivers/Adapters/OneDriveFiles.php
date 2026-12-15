<?php

namespace Elcreator\aMount\Drivers\Adapters;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\StreamWrapper;
use Justus\FlysystemOneDrive\OneDriveAdapter;
use League\Flysystem\DirectoryAttributes;
use League\Flysystem\FileAttributes;
use League\Flysystem\UnableToCheckDirectoryExistence;
use League\Flysystem\UnableToCheckFileExistence;
use League\Flysystem\UnableToListContents;
use League\Flysystem\UnableToReadFile;
use Microsoft\Graph\Model\DriveItem;
use Microsoft\Graph\Model\UploadSession;
use Throwable;

/**
 * The OneDrive adapter, with folders told from files and paths that can be used again.
 *
 * The parent answers fileExists() for anything that exists, builds listed paths from Graph's
 * percent-encoded `parentReference.path` ("My%20Photos"), joins them with the host's directory
 * separator, and reads a whole file into memory without looking at the HTTP status.
 */
class OneDriveFiles extends OneDriveAdapter
{
    /** The app's own folder, made by OneDrive on first use, when the mount may see nothing else. */
    public function getDriveRootUrl(): string
    {
        return empty($this->options['app_folder']) ? parent::getDriveRootUrl() : '/me/drive/special/approot';
    }

    /** Names go into Graph's URLs, so `#`, `?` and `%` in them must be encoded. */
    public function getUrlToPath(string $path): string
    {
        return parent::getUrlToPath(self::encode($path));
    }

    public function createUploadSession($path): UploadSession
    {
        $item = empty($this->options['app_folder'])
            ? '/' . $this->options['directory_type'] . '/' . $this->drive . '/items/root:/' . self::encode((string) $path)
            : $this->getUrlToPath((string) $path);

        return $this->graph
            ->createRequest('POST', $item . ':/createUploadSession')
            ->setReturnType(UploadSession::class)
            ->execute();
    }

    public function fileExists(string $path): bool
    {
        try {
            return $this->find($path)?->getFile() !== null;
        } catch (Throwable $e) {
            throw UnableToCheckFileExistence::forLocation($path, $e);
        }
    }

    public function directoryExists(string $path): bool
    {
        try {
            $item = $this->find($path);

            return $item !== null && $item->getFile() === null;
        } catch (Throwable $e) {
            throw UnableToCheckDirectoryExistence::forLocation($path, $e);
        }
    }

    public function listContents(string $path, bool $deep = true): iterable
    {
        $queue = [trim($path, '/')];

        try {
            while ($queue !== []) {
                $folder = array_shift($queue);

                foreach ($this->children($folder) as $item) {
                    // From the folder asked for and the item's own name, never from what Graph says the parent is.
                    $child = trim($folder . '/' . $item->getName(), '/');
                    $modified = $item->getLastModifiedDateTime()?->getTimestamp();

                    if ($item->getFile() !== null) {
                        yield new FileAttributes($child, (int) $item->getSize(), null, $modified, $item->getFile()->getMimeType());

                        continue;
                    }

                    yield new DirectoryAttributes($child, null, $modified);

                    if ($deep && $item->getFolder() !== null) {
                        $queue[] = $child;
                    }
                }
            }
        } catch (Throwable $e) {
            throw UnableToListContents::atLocation($path, $deep, $e);
        }
    }

    public function readStream(string $path)
    {
        try {
            $item = $this->find($path);
            $url = $item?->getFile() === null ? '' : (string) ($item->getProperties()['@microsoft.graph.downloadUrl'] ?? '');

            if ($url === '') {
                throw UnableToReadFile::fromLocation($path, 'OneDrive has no such file.');
            }

            return StreamWrapper::getResource($this->http()->get($url, ['stream' => true])->getBody());
        } catch (GuzzleException $e) {
            // Its message quotes the URL, which is a key to the file by itself, so it goes no further.
            throw UnableToReadFile::fromLocation($path, $e instanceof BadResponseException
                ? 'OneDrive answered HTTP ' . $e->getResponse()->getStatusCode() . '.'
                : 'The connection to OneDrive failed.');
        }
    }

    /** @return DriveItem[] */
    protected function children(string $folder): array
    {
        $url = $this->getUrlToPath($folder) . ($folder === '' ? '/children' : ':/children');
        $request = $this->graph->createCollectionRequest('GET', $url)->setReturnType(DriveItem::class);
        $items = [];

        while (!$request->isEnd()) {
            $items = array_merge($items, $request->getPage());
        }

        return $items;
    }

    protected function http(): Client
    {
        return $this->options['http'] ?? new Client(['connect_timeout' => 30, 'read_timeout' => 90]);
    }

    private function find(string $path): ?DriveItem
    {
        try {
            return $this->getDriveItem($this->getUrlToPath($path));
        } catch (ClientException $e) {
            if ($e->getResponse()->getStatusCode() === 404) {
                return null;
            }

            throw $e;
        }
    }

    private static function encode(string $path): string
    {
        return implode('/', array_map('rawurlencode', explode('/', trim($path, '/'))));
    }
}
