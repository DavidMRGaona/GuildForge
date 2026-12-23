<?php

declare(strict_types=1);

namespace Tests\Support\PrivateFiles;

use Illuminate\Filesystem\Filesystem;

/**
 * A temporary folder of the test's own for the private file store's copies: tests in parallel processes share
 * the system's one, where a prune would delete another test's upload.
 */
trait PrivateCopiesFolder
{
    private ?string $privateCopiesFolder = null;

    private function privateCopiesFolder(): string
    {
        if ($this->privateCopiesFolder === null) {
            $this->privateCopiesFolder = sys_get_temp_dir().'/private-copies-'.bin2hex(random_bytes(6));
            mkdir($this->privateCopiesFolder, 0700);
        }

        return $this->privateCopiesFolder;
    }

    /**
     * @return list<string> the names left in the folder
     */
    private function leftInPrivateCopiesFolder(): array
    {
        $names = scandir($this->privateCopiesFolder());
        $this->assertIsArray($names);

        return array_values(array_diff($names, ['.', '..']));
    }

    private function removePrivateCopiesFolder(): void
    {
        if ($this->privateCopiesFolder !== null) {
            (new Filesystem)->deleteDirectory($this->privateCopiesFolder);
            $this->privateCopiesFolder = null;
        }
    }
}
