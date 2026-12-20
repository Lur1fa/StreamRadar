<?php

namespace App\Support;

use Symfony\Component\Process\Process;
use Throwable;

/** Resolves `git describe` for installs without a configured APP_VERSION. */
class GitVersion
{
    public function __invoke(): ?string
    {
        try {
            $process = new Process(['git', 'describe', '--tags', '--always'], base_path());
            $process->setTimeout(2);
            $process->run();

            $out = trim($process->getOutput());

            return $process->isSuccessful() && $out !== '' ? $out : null;
        } catch (Throwable) {
            return null;
        }
    }
}
