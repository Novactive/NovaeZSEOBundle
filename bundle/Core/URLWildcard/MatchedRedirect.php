<?php

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Core\URLWildcard;

use Ibexa\Contracts\Core\Repository\Values\Content\URLWildcard;

final class MatchedRedirect
{
    public function __construct(
        /** The stored wildcard that matched (real id, source and destination). */
        public readonly URLWildcard $wildcard,
        /** Destination after placeholder substitution and normalisation. */
        public readonly string $destinationUrl,
        /** True when the destination is an absolute URL (no siteaccess to prepend). */
        public readonly bool $absolute,
        /** True for an HTTP redirect (in URLWildcard terms), false for an internal forward. */
        public readonly bool $redirect,
        /** The request form (full URL, URI, path...) that matched the wildcard source. */
        public readonly string $needle
    ) {
    }
}
