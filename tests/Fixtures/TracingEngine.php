<?php

namespace Typefoundry\Letterpress\Preview\Tests\Fixtures;

use Typefoundry\Letterpress\Preview\TagTracingEngine;
use Typefoundry\Letterpress\RenderedEmail;
use Typefoundry\Letterpress\TemplateSyntax;

final readonly class TracingEngine extends PlainEngine implements TagTracingEngine
{
    public function renderTraced(object $email, ?string $theme = null): RenderedEmail
    {
        return new RenderedEmail('<p data-lp-tag="0-0">Hi, Ann</p>', 'Hi, Ann', TemplateSyntax::NONE, []);
    }
}
