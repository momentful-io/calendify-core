<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\Resource;

use ApiPlatform\Metadata\ApiProperty;
use Calendify\Core\Api\Publishing\Dto\PublicationContext;
use Calendify\Core\Api\Publishing\Dto\PublicationLink;

final readonly class PublicationContextResource
{
    /** @param array{id:string,name:string,visibility:string,version:string}|null $publisher
     * @param list<array<string,mixed>> $parents
     * @param list<array<string,mixed>> $collections
     * @param array<string,mixed>|null $mainCollection Independently readable only
     */
    public function __construct(
        #[ApiProperty(identifier: true)] public string $id,
        public ?array $publisher,
        public array $parents,
        public array $collections,
        public ?string $nextAfter,
        public string $locale,
        public bool $publiclyReadable = false,
        public ?string $contextTimezone = null,
        public ?array $mainCollection = null,
    ) {}

    public static function from(PublicationContext $view): self
    {
        $publisher = $view->publisher;

        return new self(
            (string) $view->id,
            null === $publisher
                ? null
                : [
                    'id' => (string) $publisher->id,
                    'name' => $publisher->name,
                    'visibility' => $publisher->visibility,
                    'version' => $publisher->version,
                ],
            array_map(self::link(...), $view->parents),
            array_map(self::link(...), $view->collections),
            null === $view->nextAfter ? null : (string) $view->nextAfter,
            $view->locale,
            $view->publiclyReadable,
            $view->contextTimezone,
            null === $view->mainCollection ? null : self::link($view->mainCollection),
        );
    }

    /** @return array{id:string,kind:string,type:string,title:?string,titleLocale:?string} */
    public static function link(PublicationLink $link): array
    {
        return [
            'id' => (string) $link->id,
            'kind' => $link->kind->value,
            'type' => $link->type,
            'title' => $link->title,
            'titleLocale' => $link->titleLocale,
        ];
    }
}
