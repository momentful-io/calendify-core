<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Publishing;

use Calendify\Core\Api\Publishing\Dto\CollectionPatch;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Value\Text\PublicationText;

/** Retained text-rule fixtures use the current own aggregate patch without repeated value construction. */
final class TypedTextPatch
{
    /** Translate a complete entry text replacement while preserving null inheritance and explicit empty strings. */
    public static function entry(PublicationText $text): EntryPatch
    {
        $patch = EntryPatch::in($text->locale)->withTitle($text->title);
        $patch = null === $text->summary ? $patch->withoutSummary() : $patch->withSummary($text->summary);

        return null === $text->body ? $patch->withoutBody() : $patch->withBody($text->body);
    }

    /** Translate a complete collection text replacement while preserving null inheritance and explicit empty strings. */
    public static function collection(PublicationText $text): CollectionPatch
    {
        $patch = CollectionPatch::in($text->locale)->withTitle($text->title);
        $patch = null === $text->summary ? $patch->withoutSummary() : $patch->withSummary($text->summary);

        return null === $text->body ? $patch->withoutBody() : $patch->withBody($text->body);
    }
}
