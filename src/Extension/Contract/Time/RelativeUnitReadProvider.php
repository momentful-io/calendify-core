<?php

declare(strict_types=1);

namespace Calendify\Core\Extension\Contract\Time;

/**
 * Optional source-selection capability for the shared relative unit layout.
 *
 * Opting in promises exactly RelativeTimeDefinition's single `unit` semantics:
 * normalized offset_days; parameters.data.shape=date|unknown|zoned; DATE/unknown
 * durationDays in that payload. Core owns SQL and only prunes proved common units
 * without exceptions, under controlled writes after supported-write validation.
 * Rejecting or unproved wall end policies and all exceptions keep canonical evaluation.
 * Non-rejecting elapsed zoned units and skip-gap wall units with earliest start/latest end
 * may use conservative IANA window envelopes; final clocks and ordering remain canonical.
 * Complete unit slots may
 * be reused within one operation for byte-equivalent captured temporal fields,
 * parameters and exceptions at identical date/zone/composed offsets. Content,
 * series, programme, run and path identities never affect those times.
 * Core constructs every run target separately. Returning
 * false keeps every callback (including provider-specific validation/fault work).
 */
interface RelativeUnitReadProvider extends PreparedTimeRuleProvider
{
    public function supportsRelativeUnitReading(): bool;
}
