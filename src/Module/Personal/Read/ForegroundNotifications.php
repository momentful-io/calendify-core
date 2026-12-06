<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Read;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\PersonalUse\Dto\ForegroundNotification;
use Calendify\Core\Api\PersonalUse\Dto\ForegroundNotificationPage;
use Calendify\Core\Api\PersonalUse\ForegroundNotificationsInterface;
use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Temporal\Value\Window\ViewerWindow;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Payload\AccountPayloads;
use Calendify\Core\Module\Accounts\Persistence\AccountStore;
use Calendify\Core\Module\Personal\Evaluation\PersonalEvaluation;
use Calendify\Core\Module\Personal\Source\PersonalReadDiscovery;
use Calendify\Core\Module\Personal\Source\PersonalReadPlan;
use Calendify\Core\Module\Personal\Source\PersonalSources;
use Calendify\Core\Module\Personal\Source\PersonalSourceSnapshot;
use Calendify\Core\Module\Publishing\Persistence\PublicationQueries;
use Calendify\Core\Module\Publishing\PublicationContextReader;
use DateTimeZone;
use Psr\Clock\ClockInterface;

/** One current-authorized source/time read, using existing graph, account and title primitives.
 * No queue, persisted delivery history, new SQL or alternate authorization/time evaluator.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class ForegroundNotifications implements ForegroundNotificationsInterface
{
    /** @param array<string,array<string,string>> $systemMessages Stable operator keys with localized plain text */
    public function __construct(
        private ClockInterface $clock,
        private PersonalEvaluation $evaluation,
        private PersonalSources $personalSources,
        private AccountStore $accountStore,
        private PersonalReadDiscovery $personalReadDiscovery,
        private PublicationQueries $publicationQueries,
        private int $reminderMinutes = 10,
        private array $systemMessages = [],
    ) {
        if ($reminderMinutes < 1 || $reminderMinutes > 1440 || count($systemMessages) > 16) {
            throw new InvalidInput('notifications.invalid_configuration');
        }
        foreach ($systemMessages as $key => $titles) {
            $this->validateMessage($key, $titles);
        }
    }

    /** @param array<string,string> $titles */
    private function validateMessage(string $key, array $titles): void
    {
        if (!preg_match('/\A[a-z][a-z0-9_.-]{1,63}\z/', $key) || [] === $titles || count($titles) > 32) {
            throw new InvalidInput('notifications.invalid_configuration');
        }
        foreach ($titles as $locale => $title) {
            if (!preg_match('/\A[a-z]{2,3}(?:-[a-z0-9]{2,8})*\z/i', $locale) || '' === trim($title)
                || !mb_check_encoding($title, 'UTF-8')
                || mb_strlen($title) > 500) {
                throw new InvalidInput('notifications.invalid_configuration');
            }
        }
    }

    public function poll(
        AuthenticatedAccount $actor,
        ?array $known = null,
        string $locale = 'en',
    ): ForegroundNotificationPage {
        $this->validateInput($known, $locale);

        return $this->personalSources->consume(
            $actor,
            function (PersonalSourceSnapshot $source) use ($actor, $known, $locale): ForegroundNotificationPage {
                $stored = $this->accountStore->settings($source->owner->id);
                $payload = new AccountPayloads();
                $preferences = $payload->preferences($payload->data((string) $stored['preferences'], 'preferences'));
                $rows = [];
                $candidates = [];
                if ($preferences->publicationNotifications || $preferences->reminderNotifications) {
                    $plan = $this->personalReadDiscovery->discover($actor, $source);
                    if ($preferences->publicationNotifications) {
                        $this->publications($plan, $candidates, $rows);
                    }
                    if ($preferences->reminderNotifications) {
                        $this->reminders($plan, $preferences->timezone, $candidates, $rows);
                    }
                }
                if ($preferences->systemNotifications) {
                    foreach ($this->systemMessages as $key => $titles) {
                        $title = $titles[$locale] ?? $titles[explode('-', $locale)[0]] ?? $titles['en'] ?? array_values(
                            $titles,
                        )[0];
                        $candidates['system:' . $key . ':' . hash('sha256', $title)] = [
                            'type' => 'system',
                            'title' => $title,
                            'publication' => null,
                        ];
                    }
                }

                return $this->page($actor, $known, $candidates, $rows, $locale);
            },
        );
    }

    /** @param array<array-key,mixed>|null $known */
    private function validateInput(?array $known, string $locale): void
    {
        if (strlen($locale) > 35 || !preg_match('/\A[a-z]{2,3}(?:-[a-z0-9]{2,8})*\z/i', $locale)) {
            throw new InvalidInput('request.invalid');
        }
        if (null === $known) {
            return;
        }
        if (!array_is_list($known) || count($known) > 5000) {
            throw new InvalidInput('request.invalid');
        }
        foreach ($known as $key) {
            if (!is_string($key) || !preg_match('/\A[0-9a-f]{64}\z/', $key)) {
                throw new InvalidInput('request.invalid');
            }
        }
    }

    /** @param array<string,array{type:string,title:?string,publication:?Identity}> $candidates
     * @param array<string,array<string,mixed>> $rows
     */
    private function publications(PersonalReadPlan $plan, array &$candidates, array &$rows): void
    {
        foreach ($plan->graphs as $graph) {
            foreach ($graph as $row) {
                $id = Identity::fromBytes((string) $row['public_uuid']);
                if ($plan->ignores->publication($id)) {
                    continue;
                }
                $rows[(string) $id] = $row;
                $candidates['publication:' . $id] = ['type' => 'publication', 'title' => null, 'publication' => $id];
            }
        }
    }

    /** @param array<string,array{type:string,title:?string,publication:?Identity}> $candidates
     * @param array<string,array<string,mixed>> $rows
     */
    private function reminders(PersonalReadPlan $plan, string $timezone, array &$candidates, array &$rows): void
    {
        $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
        $until = $now->modify('+' . $this->reminderMinutes . ' minutes');
        $zone = new DateTimeZone($timezone);
        $from = CivilDate::fromString($now->setTimezone($zone)->format('Y-m-d'));
        $end = CivilDate::fromString($until->setTimezone($zone)->format('Y-m-d'))->plusDays(1);
        $window = ViewerWindow::create($from, $end, $zone);
        foreach ($this->evaluation->evaluate($plan, $window->evaluation) as $occurrence) {
            $time = $occurrence->time;
            if (null === $time->startUtc || $time->startUtc < $now->format('Y-m-d H:i:s.u')
                || $time->startUtc > $until->format('Y-m-d H:i:s.u')) {
                continue;
            }
            $id = $occurrence->target->publication;
            $row = $plan->context->metadata($id);
            if ('cancelled' === ($row['event_status'] ?? null)) {
                continue;
            }
            $rows[(string) $id] = $row;
            $candidates['reminder:' . $occurrence->target->key() . ':' . $time->startUtc] = [
                'type' => 'reminder',
                'title' => null,
                'publication' => $id,
            ];
        }
    }

    /** @param list<string>|null $known
     * @param array<string,array{type:string,title:?string,publication:?Identity}> $candidates
     * @param array<string,array<string,mixed>> $rows
     */
    private function page(
        AuthenticatedAccount $actor,
        ?array $known,
        array $candidates,
        array $rows,
        string $locale,
    ): ForegroundNotificationPage {
        $seen = array_fill_keys($known ?? [], true);
        $baseline = [];
        $pending = [];
        $selected = [];
        foreach ($candidates as $key => $item) {
            $fingerprint = hash(
                'sha256',
                'calendify.foreground/1:' . $actor->id . ':' . $actor->securityVersion . ':' . $key,
            );
            $baseline[] = $fingerprint;
            if (isset($seen[$fingerprint]) || (null === $known && 'system' !== $item['type'])) {
                continue;
            }
            $pending[$fingerprint] = $item;
            if (null !== $item['publication']) {
                $selected[(string) $item['publication']] = $rows[(string) $item['publication']];
            }
        }
        $titles = [];
        foreach (
            PublicationContextReader::links(
                rows: array_values($selected),
                locale: $locale,
                publicationQueries: $this->publicationQueries,
            ) as $link
        ) {
            $titles[(string) $link->id] = $link->title ?? '';
        }
        $items = [];
        foreach ($pending as $id => $item) {
            $items[] = new ForegroundNotification(
                $id,
                $item['type'],
                $item['title'] ?? $titles[(string) $item['publication']],
                $item['publication'],
            );
        }

        return new ForegroundNotificationPage($items, $baseline);
    }
}
