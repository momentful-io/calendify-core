<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Media\Persistence;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Media\Dto\MediaUseInput;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Publishing\Persistence\PublicationReadRows;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use LogicException;

/** Contextual placement SQL; every caller first admits the current publication.
 * @internal
 */
final readonly class MediaUseQueries
{
    public function __construct(private Connection $connection) {}

    /** Only cover-slot rows for already admitted page owners. Admit bytes before buffering text/crops.
     * @param list<array<string,mixed>> $publications Admitted page owners
     *
     * @return list<array<string,mixed>>
     */
    public function coverRows(array $publications): array
    {
        if (\count($publications) > 101) {
            throw new LogicException('reader.invalid_media_scope');
        }
        if ([] === $publications) {
            return [];
        }
        [$admitted, $parameters] = PublicationReadRows::admitted($publications);
        $from = (' FROM ' . Tables::MEDIA_USE . ' mu JOIN ' . Tables::PUBLICATION . ' p ON p.id=publication_id WHERE ')
            . $admitted . " AND slot_key='cover' AND CAST(slot_key AS BINARY)='cover'
            ORDER BY publication_id,locale LIMIT " . (129 * \count($publications) + 1) . ' '
            . ReaderConnection::shareLock($this->connection) . '';
        $counts = [];
        foreach (
            $this->connection->fetchAllAssociative(
                'SELECT publication_id,COALESCE(OCTET_LENGTH(alt_text),0)+COALESCE(OCTET_LENGTH(caption),0)+COALESCE(OCTET_LENGTH(crop_recipe),0) bytes'
                . $from,
                $parameters,
            ) as $size
        ) {
            $key = (string) $size['publication_id'];
            $counts[$key] = ($counts[$key] ?? 0) + 1;
            if ($counts[$key] > 128) {
                throw new OperationFailed('media.use_limit');
            }
        }

        return $this->connection->fetchAllAssociative(
            'SELECT publication_id,mu.public_uuid,asset_id,slot_key,locale,alt_text,caption,crop_recipe' . $from,
            $parameters,
        );
    }

    public function count(string $publication): int
    {
        return (int) $this->connection->fetchOne(
            ('SELECT COUNT(*) FROM ' . Tables::MEDIA_USE . ' WHERE publication_id=? ') . ReaderConnection::shareLock(
                $this->connection,
            ) . '',
            [$publication],
        );
    }

    public function place(string $publication, string $asset, MediaUseInput $input, ?string $crop): void
    {
        $locale = strtolower($input->text->locale);
        $before = $this->slot($publication, $input->slot, $locale);
        $fields = [
            'asset_id' => $asset,
            'alt_text' => $input->text->alt,
            'caption' => $input->text->caption,
            'crop_recipe' => $crop,
        ];
        if (false !== $before) {
            $this->connection->update(Tables::MEDIA_USE, $fields, ['id' => $before['id']]);

            return;
        }
        $this->connection->insert(
            Tables::MEDIA_USE,
            [
                'public_uuid' => Identity::create()->bytes(),
                'publication_id' => $publication,
                'slot_key' => $input->slot,
                'locale' => $locale,
            ] + $fields,
            ['public_uuid' => ParameterType::BINARY],
        );
    }

    /** @return array<string,mixed>|false */
    public function slot(string $publication, string $slot, string $locale): array|false
    {
        return $this->connection->fetchAssociative(
            'SELECT id,public_uuid,asset_id,slot_key,locale,alt_text,caption,crop_recipe FROM ' . Tables::MEDIA_USE
            . ' WHERE publication_id=? AND slot_key=? AND locale=? FOR UPDATE',
            [$publication, $slot, $locale],
        );
    }

    public function remove(string $publication, string $slot, string $locale): void
    {
        $this->connection->delete(
            Tables::MEDIA_USE,
            ['publication_id' => $publication, 'slot_key' => $slot, 'locale' => $locale],
        );
    }

    /** @return list<array<string,mixed>> */
    public function rows(string $publication): array
    {
        return $this->connection->fetchAllAssociative(
            ('SELECT public_uuid,asset_id,slot_key,locale,alt_text,caption,crop_recipe FROM ' . Tables::MEDIA_USE
                . ' WHERE publication_id=? ORDER BY slot_key,locale LIMIT 129 ') . ReaderConnection::shareLock(
                    $this->connection,
                ) . '',
            [$publication],
        );
    }

    /** Current catalog metadata only, no storage key or private payload.
     * @return array<string,mixed>|false
     */
    public function asset(string $asset): array|false
    {
        return $this->connection->fetchAssociative(
            ('SELECT id,public_uuid,state,width,height FROM ' . Tables::MEDIA_ASSET . ' WHERE id=? ')
            . ReaderConnection::shareLock($this->connection) . '',
            [$asset],
        );
    }
}
