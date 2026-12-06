<?php

declare(strict_types=1);

namespace Calendify\Core\Shared;

use LogicException;

/** Current Core physical identifiers; fixed names, with no configurable prefix.
 * Historical migrations retain their own immutable SQL snapshots.
 *
 * @internal
 */
final class SchemaTables
{
    public const string ACCOUNT = 'account';
    public const string ACCOUNT_ACTION = 'account_action';
    public const string ACCOUNT_CLEANUP = 'account_cleanup';
    public const string API_CLIENT_CREDENTIAL = 'api_client_credential';
    public const string API_CLIENT_SCOPE = 'api_client_scope';
    public const string CACHE_COLLECTION_ORDER = 'cache_collection_order';
    public const string CACHE_COLLECTION_READ_METADATA = 'cache_collection_read_metadata';
    public const string CACHE_EVALUATION_COVERAGE = 'cache_evaluation_coverage';
    public const string CACHE_OCCURRENCE = 'cache_occurrence';
    public const string CALENDAR_READ_MAINTENANCE = 'calendar_read_maintenance';
    public const string CALENDIFY_MIGRATION_VERSIONS = 'calendify_migration_versions';
    public const string CHALLENGE = 'challenge';
    public const string COLLECTION = 'collection';
    public const string COLLECTION_ITEM = 'collection_item';
    public const string COLLECTION_LOCATION = 'collection_location';
    public const string COLLECTION_RUN = 'collection_run';
    public const string COLLECTION_SUBSCRIPTION = 'collection_subscription';
    public const string CONTENT = 'content';
    public const string CONTENT_PERSON = 'content_person';
    public const string CORE_INSTALLATION = 'core_installation';
    public const string EXTERNAL_IDENTITY = 'external_identity';
    public const string FACET = 'facet';
    public const string FEED_CREDENTIAL = 'feed_credential';
    public const string IMPORT_RUN = 'import_run';
    public const string IMPORT_SOURCE = 'import_source';
    public const string LOCATION = 'location';
    public const string MEDIA_ASSET = 'media_asset';
    public const string MEDIA_DELETION_WORK = 'media_deletion_work';
    public const string MEDIA_PRIVACY_WORK = 'media_privacy_work';
    public const string MEDIA_TEXT = 'media_text';
    public const string MEDIA_USE = 'media_use';
    public const string OCCURRENCE_OVERRIDE = 'occurrence_override';
    public const string OWNERSHIP_GRANT = 'ownership_grant';
    public const string OWNERSHIP_MEMBER = 'ownership_member';
    public const string OWNERSHIP_OFFER = 'ownership_offer';
    public const string OWNERSHIP_SCOPE = 'ownership_scope';
    public const string PERSON = 'person';
    public const string PERSONAL_SELECTION = 'personal_selection';
    public const string PROVIDER_REQUEST = 'provider_request';
    public const string PUBLICATION = 'publication';
    public const string PUBLICATION_FACET = 'publication_facet';
    public const string PUBLICATION_LINK = 'publication_link';
    public const string PUBLICATION_SEARCH_DOCUMENT = 'publication_search_document';
    public const string PUBLICATION_SEARCH_TITLE = 'publication_search_title';
    public const string PUBLICATION_TEXT = 'publication_text';
    public const string READ_FRESHNESS = 'read_freshness';
    public const string ROLE = 'role';
    public const string ROLE_ASSIGNMENT = 'role_assignment';
    public const string SOCIAL_IDENTITY = 'social_identity';
    public const string TIME_RULE = 'time_rule';

    public static function authoredDetail(string $kind): string
    {
        return match ($kind) {
            'content' => self::CONTENT,
            'collection' => self::COLLECTION,
            default => throw new LogicException('type.invalid_kind'),
        };
    }

    public static function ownership(string $kind): string
    {
        return match ($kind) {
            'publisher' => self::ACCOUNT,
            'publication' => self::PUBLICATION,
            'media' => self::MEDIA_ASSET,
            'run' => self::COLLECTION_RUN,
            default => throw new LogicException('ownership.invalid_target'),
        };
    }
}
