<?php

declare(strict_types=1);

namespace App\Support;

use League\CommonMark\Environment\EnvironmentBuilderInterface;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Delimiter\Processor\EmphasisDelimiterProcessor;
use League\CommonMark\Extension\ConfigurableExtensionInterface;
use League\Config\ConfigurationBuilderInterface;

/** Parse emphasis alone; links, HTML and other authored syntax stay literal. */
final class CoachEmphasisExtension implements ConfigurableExtensionInterface
{
    public function configureSchema(ConfigurationBuilderInterface $builder): void
    {
        (new CommonMarkCoreExtension)->configureSchema($builder);
    }

    public function register(EnvironmentBuilderInterface $environment): void
    {
        $environment->addDelimiterProcessor(new EmphasisDelimiterProcessor('*'));
        $environment->addDelimiterProcessor(new EmphasisDelimiterProcessor('_'));
    }
}
