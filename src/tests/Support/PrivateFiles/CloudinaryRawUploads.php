<?php

declare(strict_types=1);

namespace Tests\Support\PrivateFiles;

use Cloudinary\Api\ApiResponse;
use Cloudinary\Api\Upload\UploadApi;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

/**
 * Cloudinary's own client with only the network replaced, answering raw uploads as Cloudinary does (core#1146):
 * the extension of the file name in the request is added to the public id, and `bin` is refused. A double of
 * UploadApi::upload() cannot tell, since the client is what picks that name. It keeps what each request carried
 * and the local files it was given.
 */
final class CloudinaryRawUploads extends UploadApi implements ClientInterface
{
    /** @var list<array{fields: array<string, string>, filename: string|null, contents: string}> */
    public array $uploads = [];

    /** @var list<string> the public ids asked to be deleted */
    public array $destroyed = [];

    /** @var list<string> the local files the client was asked to send */
    public array $localFiles = [];

    /** @var list<int> the permissions each of them had while it was sent */
    public array $localPermissions = [];

    /**
     * @param  array<string, mixed>  $answer  merged into the answer to every upload
     * @param  bool  $unreachable  whether the network fails instead of answering
     * @param  bool  $vanishing  whether the local file is gone by the time the client opens it
     * @param  bool  $refusingByName  whether the upload is refused with a message that names the file sent
     * @param  bool  $loggingEverything  whether the library writes all it logs, through error_log(). Left alone
     *                                   it takes its level from error_reporting(), and tests would see nothing
     */
    public function __construct(
        private readonly array $answer = [],
        private readonly bool $unreachable = false,
        private readonly bool $vanishing = false,
        private readonly bool $refusingByName = false,
        bool $loggingEverything = false,
    ) {
        parent::__construct('cloudinary://key:secret@test-cloud'.($loggingEverything ? '?logging[level]=debug' : ''));

        $this->setHttpClient($this);
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function upload(mixed $file, array $options = []): ApiResponse
    {
        if (is_string($file)) {
            $this->localFiles[] = $file;
            $this->localPermissions[] = (int) fileperms($file) & 0777;

            if ($this->vanishing) {
                unlink($file);
            }
        }

        return parent::upload($file, $options);
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        if (str_ends_with($request->getUri()->getPath(), '/destroy')) {
            parse_str((string) $request->getBody(), $fields);
            $publicId = $fields['public_id'] ?? null;
            $this->destroyed[] = is_string($publicId) ? $publicId : '';

            return $this->json(200, ['result' => 'ok']);
        }

        if (! str_ends_with($request->getUri()->getPath(), '/raw/upload')) {
            throw new RuntimeException('Unexpected request: '.$request->getUri()->getPath());
        }

        $upload = $this->parse($request);
        $this->uploads[] = $upload;

        if ($this->unreachable) {
            throw new RuntimeException('timeout');
        }

        if ($this->refusingByName) {
            return $this->json(400, ['error' => ['message' => 'Invalid file '.$upload['filename']]]);
        }

        $extension = pathinfo($upload['filename'] ?? '', PATHINFO_EXTENSION);

        if ($extension === 'bin') {
            return $this->json(400, ['error' => ['message' => 'resources with extension bin are not allowed']]);
        }

        return $this->json(200, [
            'public_id' => $upload['fields']['public_id'].($extension === '' ? '' : '.'.$extension),
            'resource_type' => 'raw',
            'type' => $upload['fields']['type'],
            'bytes' => strlen($upload['contents']),
            'secure_url' => 'https://res.cloudinary.com/test-cloud/raw/private/s--permanent--/v1/x',
            ...$this->answer,
        ]);
    }

    /**
     * @return array{fields: array<string, string>, filename: string|null, contents: string}
     */
    private function parse(RequestInterface $request): array
    {
        if (preg_match('/boundary="?([^";]+)"?/', $request->getHeaderLine('Content-Type'), $boundary) !== 1) {
            throw new RuntimeException('The upload is not a multipart request.');
        }

        $upload = ['fields' => [], 'filename' => null, 'contents' => ''];

        foreach (array_slice(explode('--'.$boundary[1], (string) $request->getBody()), 1, -1) as $part) {
            [$headers, $value] = explode("\r\n\r\n", $part, 2);
            $value = substr($value, 0, -2); // the line break before the next boundary
            $name = preg_match('/[ ;]name="([^"]*)"/', $headers, $match) === 1 ? $match[1] : '';

            if ($name === 'file') {
                $upload['filename'] = preg_match('/filename="([^"]*)"/', $headers, $match) === 1 ? $match[1] : null;
                $upload['contents'] = $value;
            } else {
                $upload['fields'][$name] = $value;
            }
        }

        return $upload;
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function json(int $status, array $body): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
    }
}
