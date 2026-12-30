<?php

declare(strict_types=1);

namespace In2code\Powermail\Tests\Functional\Fixtures;

use TYPO3\CMS\Core\Resource\Driver\LocalDriver;

/**
 * Stand-in for the driver of a remote storage (e.g. S3): every call for a local copy creates a new
 * temporary file with a random name, even if the copy is only read.
 */
final class RemoteDriver extends LocalDriver
{
    public function getFileForLocalProcessing(string $fileIdentifier, bool $writable = true): string
    {
        return $this->copyFileToTemporaryPath($fileIdentifier);
    }
}
