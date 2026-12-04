<?php
declare(strict_types=1);

namespace Componenta\Filesystem\S3;

/** Explicit wire encoding of URL-encoded LIST response fields, not logical keys. */
enum S3ListingEncoding
{
    /** Strict percent encoding: a raw '+' is rejected as ambiguous. */
    case PercentEncoded;

    /** Form-style encoding: raw '+' denotes a space; literal plus is '%2B'. */
    case FormEncoded;
}
