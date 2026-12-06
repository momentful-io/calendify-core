<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess\Value\Authority;

/** Permission actions that Core itself checks. Installed types add their own actions through their descriptors;
 * `calendify:roles actions` lists all known actions of an installation.
 */
enum CoreAction: string
{
    case RolesManage = 'roles.manage';
    case ModerationHold = 'moderation.hold';
    case ModerationRelease = 'moderation.release';
    case ModerationStatus = 'moderation.status';
    case ModerationInspect = 'moderation.inspect';
    case PublisherCreate = 'publisher.create';
    case PublisherManage = 'publisher.manage';
    case PublisherReadPrivate = 'publisher.read_private';
    case PublicationReadPrivate = 'publication.read_private';
    case PublicationDelete = 'publication.delete';
    case PublicationStatus = 'publication.status';
    case CategoryManage = 'category.manage';
    case CategoryUse = 'category.use';
    case LocationManage = 'location.manage';
    case LocationUse = 'location.use';
    case PersonManage = 'person.manage';
    case PersonUse = 'person.use';
    case MediaManage = 'media.manage';
    case MediaUse = 'media.use';
    case ContentImportFile = 'content.import_file';

    /** What a grant of this action allows, in English. */
    public function description(): string
    {
        return match ($this) {
            self::RolesManage => 'Administer the installation: roles and grants, accounts, integration clients, '
                . 'provider-role requests, ownership transfers, discovery eligibility, data retention, diagnostics, '
                . 'erasure and media purge.',
            self::ModerationHold => 'Hold a publication, so that it is no longer shown publicly.',
            self::ModerationRelease => 'Release a held publication.',
            self::ModerationStatus => 'Read the moderation status of any publication.',
            self::ModerationInspect => 'Read the content of a held publication.',
            self::PublisherCreate => 'Create managed publisher accounts.',
            self::PublisherManage => 'Manage a publisher account: its profile, its authoring list and its import sources.',
            self::PublisherReadPrivate => 'Read a private publisher account and its private details.',
            self::PublicationReadPrivate => 'Read private publications of a publisher.',
            self::PublicationDelete => 'Delete publications.',
            self::PublicationStatus => 'Read the moderation status of the publisher\'s own publications.',
            self::CategoryManage => 'Create, change and delete categories: the installation vocabulary with a global '
                . 'grant, or the vocabulary of a publisher.',
            self::CategoryUse => 'Assign categories to publications.',
            self::LocationManage => 'Create, change and delete the locations of a publisher.',
            self::LocationUse => 'Assign the locations of a publisher to publications.',
            self::PersonManage => 'Create, change and delete the people of a publisher.',
            self::PersonUse => 'Assign the people of a publisher to publications.',
            self::MediaManage => 'Upload, change and delete the media of a publisher.',
            self::MediaUse => 'Use the media of a publisher in publications.',
            self::ContentImportFile => 'Import content into the catalogue of a publisher: sources, documents and runs.',
        };
    }
}
