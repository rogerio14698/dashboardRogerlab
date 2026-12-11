<?php

namespace App\Domain\Docker;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class DockerSocketClient implements DockerClientInterface
{
    public function containers(): array
    {
        return $this->request('GET', '/containers/json?all=1');
    }

    public function action(string $containerId, string $action): void
    {
        if (! in_array($action, DockerManager::ACTIONS, true)) {
            throw new RuntimeException('Docker action is not whitelisted.');
        }
        $this->assertContainerId($containerId);

        $this->request('POST', "/containers/{$containerId}/{$action}");
    }

    private function assertContainerId(string $containerId): void
    {
        if (! preg_match(DockerManager::ID_PATTERN, $containerId)) {
            throw new RuntimeException('Invalid Docker container id.');
        }
    }

    private function request(string $method, string $uri): mixed
    {
        $response = Http::withOptions(['curl' => [CURLOPT_UNIX_SOCKET_PATH => config('services.docker.socket')]])
            ->timeout(10)
            ->send($method, 'http://localhost' . $uri);

        if ($response->failed()) {
            throw new RuntimeException('Docker Engine API request failed.');
        }

        return $response->json() ?? $response->body();
    }
}
