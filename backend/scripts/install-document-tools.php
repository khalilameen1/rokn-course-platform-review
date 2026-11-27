<?php

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';

use Symfony\Component\Process\Process;

// Install at build time, outside the public tree. No runtime network access.
$jar = __DIR__.'/../vendor/bin/tika-app-3.4.0.jar';
$digest = '023e7cd72f8e07a44e8dd49a168b5ae44ad9eaf1d4178319803c35057becad7b21f3cbcb35df5f7f5df1e111322c7a3bab077d122e5790d0c4ff7d6a30857e81';
(new Process(['java', '-version']))->mustRun();
(new Process(['pdfinfo', '-v']))->mustRun();
if (! is_file($jar) || hash_file('sha512', $jar) !== $digest) {
    $tmp = tempnam(dirname($jar), 'tika-');
    if ($tmp === false) {
        throw new RuntimeException('Could not allocate a temporary file for Apache Tika.');
    }
    try {
        (new Process(['curl', '--fail', '--location', '--silent', '--show-error', '--output', $tmp,
            'https://repo.maven.apache.org/maven2/org/apache/tika/tika-app/3.4.0/tika-app-3.4.0.jar'],
            timeout: 300))->mustRun();
        if (hash_file('sha512', $tmp) !== $digest || ! rename($tmp, $jar)) {
            throw new RuntimeException('Could not install the verified Apache Tika release.');
        }
    } finally {
        if (is_file($tmp)) {
            unlink($tmp);
        }
    }
}
