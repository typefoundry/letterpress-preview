<?php

namespace Typefoundry\Letterpress\Preview;

use Typefoundry\Letterpress\RenderedEmail;

/**
 * An engine that says which tag of the template has made an element: the preview shows one on the other.
 */
interface TagTracingEngine extends PreviewEngine
{
    /**
     * As render(), the elements with the attribute TagTrace::ATTRIBUTE.
     */
    public function renderTraced(object $email, ?string $theme = null): RenderedEmail;
}
