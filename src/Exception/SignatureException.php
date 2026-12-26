<?php

declare(strict_types=1);

namespace PdfGigi\Exception;

/** A webhook call whose signature does not match, is malformed or is too old. */
class SignatureException extends PdfGigiException
{
}
