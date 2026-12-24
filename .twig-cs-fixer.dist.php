<?php

declare(strict_types=1);

use TwigCsFixer\Config\Config;
use TwigCsFixer\Rules\Whitespace\IndentRule;
use TwigCsFixer\Ruleset\Ruleset;
use TwigCsFixer\Standard\TwigCsFixer;

$ruleset = new Ruleset();
$ruleset->addStandard(new TwigCsFixer());
$ruleset->overrideRule(new IndentRule(spaceRatio: 2));

return (new Config())
    ->setRuleset($ruleset)
    ->setCacheFile('.cache/twig-cs-fixer.cache');
