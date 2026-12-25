<?php

namespace Typefoundry\Letterpress\Preview\Tests\Fixtures;

use Typefoundry\Letterpress\Email\TemplateEmail;
use Typefoundry\Letterpress\Preview\PreviewEngine;
use Typefoundry\Letterpress\RenderedEmail;
use Typefoundry\Letterpress\TemplateSyntax;
use Typefoundry\Letterpress\Theme\Theme;
use Typefoundry\Letterpress\Theme\Themes;

/**
 * The smallest engine: one e-mail, "emails/order".
 */
final readonly class PlainEngine implements PreviewEngine
{
    /**
     * @param list<string> $emails
     */
    public function __construct(
        private array $emails = ['template:emails/order'],
        private string $html = '<p>Hi, Ann</p>',
    ) {
    }

    public function language(): string
    {
        return 'blade';
    }

    public function help(): string
    {
        return 'Add a <b>view</b>.';
    }

    public function emails(): array
    {
        return $this->emails;
    }

    public function hasPreview(string $email): bool
    {
        return true;
    }

    public function folder(string $email): string
    {
        return 'emails';
    }

    public function create(string $email, ?string $scenario = null): object
    {
        return new TemplateEmail(TemplateEmail::templateOf($email), ['name' => 'Ann']);
    }

    public function template(object $email): ?string
    {
        return $email instanceof TemplateEmail ? $email->template : null;
    }

    public function subject(object $email): string
    {
        return 'Order of Ann';
    }

    public function render(object $email, ?string $theme = null): RenderedEmail
    {
        return new RenderedEmail($this->html, 'Hi, Ann', TemplateSyntax::NONE, []);
    }

    public function themes(): Themes
    {
        return new Themes([Themes::DEFAULT => new Theme()], Themes::DEFAULT);
    }

    public function source(string $template): array
    {
        return ['name' => $template, 'path' => null, 'code' => '<p>Hi, {{ $name }}</p>'];
    }

    public function errorView(\Throwable $exception, ?string $projectDirectory, ?object $fileLinkFormatter): array
    {
        throw $exception;
    }
}
