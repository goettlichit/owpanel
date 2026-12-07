<?php

namespace Database\Factories;

use App\Models\DockerApp;
use App\Models\Server;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DockerApp>
 */
class DockerAppFactory extends Factory
{
    protected $model = DockerApp::class;

    public function definition(): array
    {
        return [
            'server_id' => Server::factory()->application(),
            'name' => 'app-'.fake()->unique()->numberBetween(100, 999),
            'compose' => "services:\n  web:\n    image: nginx:alpine\n",
            'env' => "SECRET=s3cret\n",
            'status' => DockerApp::STATUS_RUNNING,
            'services' => [['service' => 'web', 'state' => 'running', 'health' => '', 'image' => 'nginx:alpine', 'exit_code' => 0, 'started_at' => '2026-12-06T21:16:05Z']],
        ];
    }
}
