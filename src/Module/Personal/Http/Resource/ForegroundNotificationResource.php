<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Http\Resource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation;
use Calendify\Core\Api\PersonalUse\Dto\ForegroundNotificationPage;
use Calendify\Core\Module\Personal\Http\State\ForegroundNotificationProcessor;

#[ApiResource(operations: [
    new Post(
        uriTemplate: '/account/notifications/poll',
        status: 200,
        input: ForegroundNotificationInput::class,
        read: false,
        name: 'calendify_foreground_notifications',
        processor: ForegroundNotificationProcessor::class,
        extraProperties: ['documentation' => ['security' => 'bearer']],
        openapi: new Operation(
            description: 'Read-only foreground poll for the current human and current account opt-ins. POST keeps the private ephemeral baseline out of URLs. Body: known (null or up to 5000 SHA256 fingerprints from the preceding complete response), locale. Null baselines existing subscribed entries and already-eligible reminders, preventing catch-up after opening. New timed reminders use a default 10-minute configurable lead; current configured system messages may be returned immediately. Known values suppress only delivery and never grant rights. Return items plus the complete replacement known baseline, held only in open-app memory. No queue/history/background catch-up, account selector, query or entity condition headers. Unknown DATE clocks are not invented. Evaluation refusal returns no partial baseline. JSON/XML, private/no-store.',
        ),
    ),
],
    normalizationContext: ['skip_null_values' => false], denormalizationContext: ['allow_extra_attributes' => false], paginationEnabled: false)]
final readonly class ForegroundNotificationResource
{
    /** @param list<array{id:string,type:string,title:string,publication:?string}> $items
     * @param list<string> $known
     */
    public function __construct(public array $items, public array $known) {}

    public static function from(ForegroundNotificationPage $page): self
    {
        return new self(array_map(static fn($item): array => [
            'id' => $item->id,
            'type' => $item->type,
            'title' => $item->title,
            'publication' => null === $item->publication ? null : (string) $item->publication,
        ], $page->items), $page->known);
    }
}
