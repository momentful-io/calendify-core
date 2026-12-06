<?php

declare(strict_types=1);

namespace Calendify\Core\Shared\Http;

use Calendify\Core\Module\Accounts\Http\Resource\AccountIdentityResource;
use Calendify\Core\Module\Accounts\Http\Resource\AccountLoginMethodsResource;
use Calendify\Core\Module\Accounts\Http\Resource\AccountProfileResource;
use Calendify\Core\Module\Accounts\Http\Resource\AccountRevisionResource;
use Calendify\Core\Module\Accounts\Http\Resource\AccountSettingsResource;
use Calendify\Core\Module\Accounts\Http\Resource\CaptchaResource;
use Calendify\Core\Module\Accounts\Http\Resource\ClientTokenResource;
use Calendify\Core\Module\Accounts\Http\Resource\CurrentAccountResource;
use Calendify\Core\Module\Accounts\Http\Resource\OwnershipOfferResource;
use Calendify\Core\Module\Accounts\Http\Resource\OwnershipStateResource;
use Calendify\Core\Module\Accounts\Http\Resource\PasswordActionsResource;
use Calendify\Core\Module\Accounts\Http\Resource\ProfileAddressResource;
use Calendify\Core\Module\Accounts\Http\Resource\ProviderLinkActionsResource;
use Calendify\Core\Module\Accounts\Http\Resource\ProviderProofActionsResource;
use Calendify\Core\Module\Accounts\Http\Resource\ProviderRoleRequestResource;
use Calendify\Core\Module\Accounts\Http\Resource\RegistrationActionsResource;
use Calendify\Core\Module\Accounts\Http\Resource\SessionActionsResource;
use Calendify\Core\Module\Accounts\Http\Resource\SessionRevocationResource;
use Calendify\Core\Module\Accounts\Http\Resource\SocialAuthorizationResource;
use Calendify\Core\Module\Accounts\Http\Resource\SocialCompletionResource;
use Calendify\Core\Module\Accounts\Http\Resource\SocialProvidersResource;
use Calendify\Core\Module\Calendar\Http\Resource\CollectionOccurrencesResource;
use Calendify\Core\Module\Calendar\Http\Resource\SeriesOccurrencesResource;
use Calendify\Core\Module\Catalogue\Http\Resource\CatalogueOccurrencesResource;
use Calendify\Core\Module\Catalogue\Http\Resource\CataloguePageResource;
use Calendify\Core\Module\Catalogue\Http\Resource\DiscoveryPageResource;
use Calendify\Core\Module\Catalogue\Http\Resource\DiscoverySectionsResource;
use Calendify\Core\Module\Catalogue\Http\Resource\ProgrammeOutlineResource;
use Calendify\Core\Module\Importing\Http\Resource\BulkImportResource;
use Calendify\Core\Module\Importing\Http\Resource\ImportRunResource;
use Calendify\Core\Module\Importing\Http\Resource\ImportSourceResource;
use Calendify\Core\Module\Media\Http\Resource\MediaAssetResource;
use Calendify\Core\Module\Media\Http\Resource\MediaViewsResource;
use Calendify\Core\Module\Personal\Http\Resource\FavoriteSessionsExportResource;
use Calendify\Core\Module\Personal\Http\Resource\FavoriteSessionsResource;
use Calendify\Core\Module\Personal\Http\Resource\FeedCredentialPageResource;
use Calendify\Core\Module\Personal\Http\Resource\FeedCredentialResource;
use Calendify\Core\Module\Personal\Http\Resource\ForegroundNotificationResource;
use Calendify\Core\Module\Personal\Http\Resource\PersonalMarkResource;
use Calendify\Core\Module\Personal\Http\Resource\PersonalStreamResource;
use Calendify\Core\Module\Personal\Http\Resource\PrivateFeedExportResource;
use Calendify\Core\Module\Personal\Http\Resource\ProgrammeRunExportResource;
use Calendify\Core\Module\Personal\Http\Resource\ProgrammeRunPageResource;
use Calendify\Core\Module\Personal\Http\Resource\ProgrammeRunResource;
use Calendify\Core\Module\Privacy\Http\Resource\ErasureResultResource;
use Calendify\Core\Module\Publishing\Http\Resource\CategoryPageResource;
use Calendify\Core\Module\Publishing\Http\Resource\CategoryResource;
use Calendify\Core\Module\Publishing\Http\Resource\CollectionExportResource;
use Calendify\Core\Module\Publishing\Http\Resource\CollectionResource;
use Calendify\Core\Module\Publishing\Http\Resource\DeletionPreviewResource;
use Calendify\Core\Module\Publishing\Http\Resource\EditorialPageResource;
use Calendify\Core\Module\Publishing\Http\Resource\EntryExportResource;
use Calendify\Core\Module\Publishing\Http\Resource\EntryResource;
use Calendify\Core\Module\Publishing\Http\Resource\EventRelationChoicesResource;
use Calendify\Core\Module\Publishing\Http\Resource\LocationPageResource;
use Calendify\Core\Module\Publishing\Http\Resource\LocationResource;
use Calendify\Core\Module\Publishing\Http\Resource\MainCollectionChoicesResource;
use Calendify\Core\Module\Publishing\Http\Resource\MembershipPageResource;
use Calendify\Core\Module\Publishing\Http\Resource\MembershipResource;
use Calendify\Core\Module\Publishing\Http\Resource\PersonPageResource;
use Calendify\Core\Module\Publishing\Http\Resource\PersonProfileResource;
use Calendify\Core\Module\Publishing\Http\Resource\PersonResource;
use Calendify\Core\Module\Publishing\Http\Resource\PublicationEditingResource;
use Calendify\Core\Module\Publishing\Http\Resource\PublicationResource;
use Calendify\Core\Module\Publishing\Http\Resource\PublisherEditingResource;
use Calendify\Core\Module\Publishing\Http\Resource\RelatedEntriesResource;

/** Explicit Core metadata ownership; unrelated resources can share any URL prefix.
 * This explicit finite resource ownership list prevents unrelated host resources from acquiring Core policy.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final class OwnedResources
{
    public static function contains(?string $class): bool
    {
        return \in_array($class, [
            AccountIdentityResource::class,
            AccountLoginMethodsResource::class,
            AccountProfileResource::class,
            AccountSettingsResource::class,
            BulkImportResource::class,
            CollectionOccurrencesResource::class,
            CatalogueOccurrencesResource::class,
            PersonalStreamResource::class,
            FavoriteSessionsResource::class,
            ProgrammeRunExportResource::class,
            FavoriteSessionsExportResource::class,
            EntryExportResource::class,
            CollectionExportResource::class,
            CaptchaResource::class,
            CataloguePageResource::class,
            CategoryPageResource::class,
            CategoryResource::class,
            ClientTokenResource::class,
            CollectionResource::class,
            DeletionPreviewResource::class,
            DiscoveryPageResource::class,
            DiscoverySectionsResource::class,
            EntryResource::class,
            ErasureResultResource::class,
            EventRelationChoicesResource::class,
            FeedCredentialPageResource::class,
            FeedCredentialResource::class,
            ForegroundNotificationResource::class,
            ImportRunResource::class,
            ImportSourceResource::class,
            LocationPageResource::class,
            LocationResource::class,
            MainCollectionChoicesResource::class,
            MediaAssetResource::class,
            MediaViewsResource::class,
            MembershipPageResource::class,
            MembershipResource::class,
            OwnershipOfferResource::class,
            OwnershipStateResource::class,
            PasswordActionsResource::class,
            PersonPageResource::class,
            PersonProfileResource::class,
            PersonResource::class,
            PersonalMarkResource::class,
            ProfileAddressResource::class,
            ProgrammeOutlineResource::class,
            ProgrammeRunPageResource::class,
            ProgrammeRunResource::class,
            ProviderLinkActionsResource::class,
            ProviderProofActionsResource::class,
            ProviderRoleRequestResource::class,
            PublicationResource::class,
            RegistrationActionsResource::class,
            RelatedEntriesResource::class,
            SessionActionsResource::class,
            SessionRevocationResource::class,
            SocialAuthorizationResource::class,
            SocialProvidersResource::class,
            SocialCompletionResource::class,
            PrivateFeedExportResource::class,
            CurrentAccountResource::class,
            AccountRevisionResource::class,
            PublisherEditingResource::class,
            PublicationEditingResource::class,
            EditorialPageResource::class,
            SeriesOccurrencesResource::class,
        ], true);
    }
}
