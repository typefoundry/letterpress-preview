<?php

namespace Typefoundry\Letterpress\Preview;

use Typefoundry\Letterpress\RenderedEmail;
use Typefoundry\Letterpress\Theme\Themes;

/**
 * What the preview and the export need of a template engine and of its framework: the e-mails, and how one is built.
 *
 * An e-mail is named by its class, or by the id of a template alone (TemplateEmail::id()).
 */
interface PreviewEngine
{
    /**
     * The language of the templates for the highlighting, a key of CodeHighlighter::LABELS: "twig", "blade".
     */
    public function language(): string;

    /**
     * How to add an e-mail, HTML: shown when there are none.
     */
    public function help(): string;

    /**
     * @return list<string>
     */
    public function emails(): array;

    /**
     * Whether the e-mail has the data of a preview.
     */
    public function hasPreview(string $email): bool;

    /**
     * The folder of the e-mail in the preview and the export: "emails/orders"; null: none.
     */
    public function folder(string $email): ?string;

    /**
     * The e-mail with the data of its preview.
     *
     * @param string|null $scenario a name of previewScenarios(); null: previewProps() as it is
     */
    public function create(string $email, ?string $scenario = null): object;

    /**
     * The template of an e-mail made by create(); null: not known.
     */
    public function template(object $email): ?string;

    public function subject(object $email): ?string;

    /**
     * @param string|null $theme over the one of the e-mail
     */
    public function render(object $email, ?string $theme = null): RenderedEmail;

    public function themes(): Themes;

    /**
     * A template as it is written; null: the engine does not know it.
     *
     * @return array{name: string, path: ?string, code: string}|null
     */
    public function source(string $template): ?array;

    /**
     * An exception of create() or render() for the page: ErrorView::create().
     *
     * @param object|null $fileLinkFormatter format($file, $line) gives the link to the IDE
     *
     * @return array<string, mixed>
     */
    public function errorView(\Throwable $exception, ?string $projectDirectory, ?object $fileLinkFormatter): array;
}
