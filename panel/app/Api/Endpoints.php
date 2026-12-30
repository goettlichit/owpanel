<?php

namespace App\Api;

use App\Models\ApiToken;
use Illuminate\Routing\Route;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route as Router;

/**
 * What the API offers, for the overview under System -> API (E-271). Read
 * from the routes themselves, so the list cannot fall behind; a test asks
 * for a text in api.endpoints for each of them.
 */
final class Endpoints
{
    /**
     * In the order of the rights on the page, /token first.
     *
     * @return Collection<int, array{key: string, method: string, path: string, ability: ?string, write: bool}>
     */
    public static function all(): Collection
    {
        return collect(Router::getRoutes()->getRoutes())
            ->filter(fn (Route $route) => str_starts_with($route->uri(), 'api/v1/'))
            ->map(function (Route $route): array {
                $ability = collect($route->gatherMiddleware())
                    ->first(fn ($middleware) => is_string($middleware) && str_starts_with($middleware, 'api.ability:'));
                $ability = $ability === null ? null : substr($ability, strlen('api.ability:'));

                return [
                    'key' => str_replace(['.', '-'], '_', substr((string) $route->getName(), strlen('api.'))),
                    'method' => collect($route->methods())->reject(fn (string $method) => $method === 'HEAD')->first(),
                    // Each address holds one ID at most.
                    'path' => (string) preg_replace('/\{[a-z]+\}/', '{id}', substr($route->uri(), strlen('api/v1'))),
                    'ability' => $ability,
                    'write' => $ability !== null && ApiToken::isWriteAbility($ability),
                ];
            })
            ->sortBy(fn (array $endpoint) => $endpoint['ability'] === null ? -1 : array_search($endpoint['ability'], ApiToken::ABILITIES, true))
            ->values();
    }
}
