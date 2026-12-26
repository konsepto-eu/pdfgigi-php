<?php

declare(strict_types=1);

namespace PdfGigi\Exception;

/** No answer came within the client's timeout. */
class TimeoutException extends ConnectionException
{
}
