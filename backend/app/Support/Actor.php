<?php

namespace App\Support;

/** Who is acting: a signed-in user, an API client, the system or an automation rule. */
final class Actor
{
    /** @param list<string> $scopes */
    public function __construct(
        public readonly string $type = 'system',
        public readonly ?string $id = null,
        public readonly array $scopes = ['*'],
        public readonly string $environment = 'live',
        public readonly ?array $warehouseScope = null,
    ) {}

    public static function current(): self
    {
        return app()->bound(self::class) ? app(self::class) : new self;
    }

    public static function become(self $actor): void
    {
        app()->instance(self::class, $actor);
    }

    public function can(string $scope): bool
    {
        return in_array('*', $this->scopes, true) || in_array($scope, $this->scopes, true);
    }

    public function userId(): ?string
    {
        return $this->type === 'user' ? $this->id : null;
    }
}
