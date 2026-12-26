<?php

namespace Typefoundry\Letterpress\Preview;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Profiler\Profiler;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\LocaleAwareInterface;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Typefoundry\Letterpress\Email\EmailPreview;
use Typefoundry\Letterpress\Email\TemplateEmail;
use Typefoundry\Letterpress\Highlight\CodeHighlighter;
use Typefoundry\Letterpress\Inspection\Accessibility\AccessibilityChecker;
use Typefoundry\Letterpress\Inspection\Compatibility\CompatibilityChecker;
use Typefoundry\Letterpress\Inspection\Compatibility\CompatibilityIssue;
use Typefoundry\Letterpress\Inspection\Lint\ContentLinter;
use Typefoundry\Letterpress\Inspection\Lint\EmailWarning;
use Typefoundry\Letterpress\RenderedEmail;
use Typefoundry\Letterpress\Theme\ThemeChecker;
use Typefoundry\Letterpress\Theme\Themes;

/**
 * The preview of the e-mails, like "email dev" of React Email: every e-mail of the application, rendered with
 * the data of its previewProps(); any width, any theme, the HTML and the text version, the checks, the time of
 * each component, a test send, and a reload when the templates change.
 *
 * For the development only: it has no access control and sends test e-mails. The routes are of the package of the
 * framework, with the names ROUTE_*.
 */
final readonly class EmailPreviewController
{
    public const ROUTE_INDEX = '_email_preview';
    public const ROUTE_EMAIL = '_email_preview_email';
    public const ROUTE_HTML = '_email_preview_html';
    public const ROUTE_TEXT = '_email_preview_text';
    public const ROUTE_STATUS = '_email_preview_status';
    public const ROUTE_SEND = '_email_preview_send';
    public const ROUTE_ASSET = '_email_preview_asset';

    /** The template engines of "As received", by syntax: assets of the package */
    private const ENGINES = ['liquid' => 'liquid.min.js', 'velocity' => 'velocity.min.js', 'handlebars' => 'handlebars.min.js', 'mustache' => 'mustache.min.js'];

    /** What the frame shows: the tab open first, ?view=text */
    private const VIEWS = ['preview', 'source', 'text', 'twig'];

    /** The mail clients of the Inbox view, in their order: "inbox_clients" of the configuration */
    public const INBOX_CLIENTS = ['gmail_web', 'yandex_web', 'mailru_web', 'outlook_web', 'apple_mail_mac', 'gmail_app', 'ios_mail', 'outlook_app'];
    private const DEVICES = ['desktop', 'mobile'];

    /**
     * @param Profiler|null             $profiler          is disabled: the web debug toolbar must not get into the preview or the e-mail
     * @param MailerInterface|null      $mailer            sends a test e-mail from the preview
     * @param CompatibilityChecker|null $compatibility     checks the e-mail against Can I email
     * @param object|null               $fileLinkFormatter format($file, $line): the files of an error open in the IDE
     * @param LocaleAwareInterface|null $translator        of the application: an e-mail in another language, ?locale=en
     * @param list<string>              $locales           the languages of the switch
     * @param list<string>              $inboxClients      the mail clients of the Inbox view, of INBOX_CLIENTS
     * @param array<string, string>     $mailerDsns        the transports of the mailer of the application:
     *                                                     null:// sends nowhere, the preview says it
     */
    public function __construct(
        private PreviewEngine $engine,
        private UrlGeneratorInterface $urlGenerator,
        private ?Profiler $profiler = null,
        private ?MailerInterface $mailer = null,
        private ?CompatibilityChecker $compatibility = null,
        private ?string $projectDirectory = null,
        private ?object $fileLinkFormatter = null,
        private ?LocaleAwareInterface $translator = null,
        private array $locales = [],
        private array $inboxClients = self::INBOX_CLIENTS,
        private array $mailerDsns = [],
    ) {
    }

    public function index(): Response
    {
        $this->profiler?->disable();

        return new Response($this->page(null, 'preview', 'desktop'));
    }

    public function email(Request $request, string $email): Response
    {
        $this->profiler?->disable();

        $view = \in_array($view = (string) $request->query->get('view'), self::VIEWS, true) ? $view : 'preview';
        $device = \in_array($device = (string) $request->query->get('device'), self::DEVICES, true) ? $device : 'desktop';

        $class = $this->find($email);

        return new Response($this->withLocale($this->locale($request), fn (): string => $this->page($class, $view, $device, $this->theme($request), $this->scenario($request, $class), $this->locale($request))));
    }

    /**
     * The e-mail itself; ?tags=1: for the frame of the page, its elements know their tags (TagTrace); ?download=1: as a
     * file; ?thumb=1: light, for a card of the index.
     */
    public function html(Request $request, string $email): Response
    {
        $this->profiler?->disable();

        $class = $this->find($email);
        $rendered = $this->render($class, $this->theme($request), $this->scenario($request, $class), $this->locale($request), $request->query->getBoolean('tags'));
        if (!$rendered instanceof RenderedEmail) {
            return new Response(ErrorPage::html($rendered), Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        if ($request->query->getBoolean('thumb')) {
            $response = new Response(self::thumbnail($rendered->html));
            // The same e-mail as the last time: 304, the browser has it
            $response->setEtag(md5((string) $response->getContent()));
            $response->isNotModified($request);

            return $response;
        }

        $response = new Response($rendered->html);
        if ($request->query->getBoolean('download')) {
            $response->headers->set('Content-Disposition', \sprintf('attachment; filename="%s.html"', self::shortName($class)));
        }

        return $response;
    }

    /**
     * The HTML of a card of the index: no comments (those of Outlook too), and the images wait in data-src: the page
     * loads the ones the card shows.
     */
    private static function thumbnail(string $html): string
    {
        $html = (string) preg_replace('/<!--.*?-->/s', '', $html);

        return (string) preg_replace_callback(
            '/<(?:img|source)\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/i',
            // Not in a value: alt="src=…"
            static fn (array $tag): string => (string) preg_replace('/(?:"[^"]*"|\'[^\']*\')(*SKIP)(*FAIL)|(?<=\s)(src|srcset)(?=\s*=)/i', 'data-$1', $tag[0]),
            $html,
        );
    }

    public function text(Request $request, string $email): Response
    {
        $this->profiler?->disable();

        $class = $this->find($email);
        $rendered = $this->render($class, $this->theme($request), $this->scenario($request, $class), $this->locale($request));

        return new Response(
            $rendered instanceof RenderedEmail ? $rendered->text : $rendered->getMessage(),
            $rendered instanceof RenderedEmail ? Response::HTTP_OK : Response::HTTP_INTERNAL_SERVER_ERROR,
            ['Content-Type' => 'text/plain; charset=UTF-8'],
        );
    }

    /**
     * A hash of the rendered e-mail: the page reloads when it changes, after an edit of a template or a class.
     */
    public function status(Request $request, string $email): JsonResponse
    {
        $this->profiler?->disable();

        $class = $this->find($email);
        $rendered = $this->render($class, $this->theme($request), $this->scenario($request, $class), $this->locale($request));

        return new JsonResponse([
            'hash' => $rendered instanceof RenderedEmail
                ? md5($rendered->html.$rendered->text.serialize(array_map('strval', $rendered->warnings)))
                : md5($rendered::class.$rendered->getMessage()),
        ]);
    }

    /**
     * A test send of the e-mail with the mailer of the application: { to, from }.
     */
    public function send(Request $request, string $email): JsonResponse
    {
        $this->profiler?->disable();

        if (null === $this->mailer || !class_exists(Email::class)) {
            return new JsonResponse(['error' => 'Install symfony/mailer to send the e-mails: composer require symfony/mailer'], Response::HTTP_BAD_REQUEST);
        }

        // null://null "sends" every e-mail and says nothing: the default of a new application
        if ([] !== $this->mailerDsns && [] === array_filter($this->mailerDsns, static fn (string $dsn): bool => !str_starts_with(strtolower(trim($dsn)), 'null://'))) {
            return new JsonResponse([
                'error' => \sprintf('The mailer of the application sends nowhere (%s): nothing would be sent. Give it a real transport (MAILER_DSN in Symfony, MAIL_MAILER in Laravel): smtp://localhost:1025 of Mailpit to see the e-mail, or the one of your mail service.', implode(', ', $this->mailerDsns)),
            ], Response::HTTP_BAD_REQUEST);
        }

        $payload = $request->toArray();
        $to = trim((string) ($payload['to'] ?? ''));
        $from = trim((string) ($payload['from'] ?? ''));
        if ('' === $to || '' === $from) {
            return new JsonResponse(['error' => 'Give the recipient and the sender.'], Response::HTTP_BAD_REQUEST);
        }

        $class = $this->find($email);
        $rendered = $this->render($class, $this->theme($request), $this->scenario($request, $class), $this->locale($request));
        if (!$rendered instanceof RenderedEmail) {
            return new JsonResponse(['error' => $rendered->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $this->mailer->send((new Email())
                ->from(Address::create($from))
                ->to(Address::create($to))
                ->subject($this->withLocale($this->locale($request), fn (): ?string => $this->engine->subject($this->engine->create($class, $this->scenario($request, $class)))) ?? self::shortName($class))
                ->html($rendered->html)
                ->text($rendered->text));
        } catch (\Throwable $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], Response::HTTP_BAD_GATEWAY);
        }

        return new JsonResponse(['sent' => $to]);
    }

    /**
     * A template engine of "As received" (liquidjs, velocityjs, handlebars.js, mustache.js): in the package, so the preview works offline.
     */
    public function asset(string $file): Response
    {
        if (!\in_array($file, self::ENGINES, true)) {
            throw new NotFoundHttpException(\sprintf('No preview asset "%s".', $file));
        }

        $response = new Response((string) file_get_contents(self::assetFile($file)), 200, ['Content-Type' => 'text/javascript; charset=UTF-8']);
        // The URL has the hash of the file: cached until the file changes
        $response->setPublic();
        $response->setMaxAge(31536000);
        $response->headers->addCacheControlDirective('immutable');

        return $response;
    }

    /**
     * App\Email\WelcomeEmail → App.Email.WelcomeEmail: a part of the URL.
     */
    public static function id(string $class): string
    {
        // A template alone: template.promo.black-friday
        if (TemplateEmail::is($class)) {
            return 'template.'.str_replace('/', '.', (string) preg_replace(TemplateEmail::SUFFIX, '', TemplateEmail::templateOf($class)));
        }

        return str_replace('\\', '.', $class);
    }

    private function page(?string $class, string $view, string $device, ?string $theme = null, ?string $scenario = null, ?string $locale = null): string
    {
        $emails = [];
        foreach ($this->engine->emails() as $email) {
            $emails[] = [
                'class' => $email,
                'name' => self::shortName($email),
                'namespace' => self::namespaceOf($email),
                'directory' => $this->engine->folder($email),
                'url' => $this->url(self::ROUTE_EMAIL, $email, ['theme' => $theme]),
                // The e-mail alone, light, for the thumbnails of the index
                'frameUrl' => $this->url(self::ROUTE_HTML, $email, ['theme' => $theme, 'thumb' => 1]),
                'active' => $email === $class,
                'hasPreview' => $this->engine->hasPreview($email),
            ];
        }

        if (null === $class) {
            return $this->renderPage($emails, null);
        }

        $current = [
            'class' => $class,
            'name' => self::shortName($class),
            'namespace' => self::namespaceOf($class),
            'template' => null,
            'syntax' => null,
            'subject' => null,
            'error' => null,
            'errorClass' => null,
            'errorView' => null,
            'html' => '',
            'text' => '',
            // The template as it is written, highlighted: the view of the template
            'twig' => null,
            'warnings' => [],
            'size' => 0,
            'profile' => null,
            'theme' => $theme,
            'view' => $view,
            'device' => $device,
            'frameUrl' => $this->url(self::ROUTE_HTML, $class, ['theme' => $theme, 'scenario' => $scenario, 'locale' => $locale]),
            'downloadUrl' => $this->url(self::ROUTE_HTML, $class, ['theme' => $theme, 'scenario' => $scenario, 'locale' => $locale, 'download' => 1]),
            'statusUrl' => $this->url(self::ROUTE_STATUS, $class, ['theme' => $theme, 'scenario' => $scenario, 'locale' => $locale]),
            'sendUrl' => null !== $this->mailer ? $this->url(self::ROUTE_SEND, $class, ['theme' => $theme, 'scenario' => $scenario, 'locale' => $locale]) : null,
            'compatibility' => null,
            'accessibility' => [],
            // Both of them, for the Checks tab: level → warnings, the errors first
            'checks' => [],
            // "As received": the substitutions of previewSubstitutions(), the engine that fills them (null: simple)
            'substitutions' => [],
            'engineUrl' => null,
            // The scenarios of previewScenarios(): name → url, the data of previewProps() first
            'scenarios' => [],
            'scenario' => $scenario,
            // The languages: name → url; empty with fewer than two locales or without a translator
            'locales' => [],
            'inboxClients' => $this->inboxClients,
            'locale' => $locale ?? $this->translator?->getLocale(),
            // The text next to the subject in the inbox; from the start of the e-mail when it has no <twig:Preview>
            'preheader' => '',
            'preheaderFromBody' => false,
            // The frame of the page: with the tags of the template, for the code next to it
            'tracedUrl' => $this->url(self::ROUTE_HTML, $class, ['theme' => $theme, 'scenario' => $scenario, 'locale' => $locale, 'tags' => $this->engine instanceof TagTracingEngine ? 1 : null]),
            // Of the plain page
            'viewUrls' => [],
            'deviceUrls' => [],
        ];

        if (null !== $this->translator && \count($this->locales) > 1) {
            foreach ($this->locales as $name) {
                $current['locales'][$name] = $this->url(self::ROUTE_EMAIL, $class, ['theme' => $theme, 'scenario' => $scenario, 'locale' => $name]);
            }
        }
        $scenarios = EmailPreview::scenarios($class);
        if ([] !== $scenarios) {
            $current['scenarios']['Default data'] = $this->url(self::ROUTE_EMAIL, $class, ['theme' => $theme, 'locale' => $locale]);
            foreach ($scenarios as $name) {
                $current['scenarios'][$name] = $this->url(self::ROUTE_EMAIL, $class, ['theme' => $theme, 'scenario' => $name, 'locale' => $locale]);
            }
        }
        foreach (self::VIEWS as $name) {
            $current['viewUrls'][$name] = $this->url(self::ROUTE_EMAIL, $class, ['view' => $name, 'device' => $device, 'theme' => $theme, 'scenario' => $scenario, 'locale' => $locale]);
        }
        foreach (self::DEVICES as $name) {
            $current['deviceUrls'][$name] = $this->url(self::ROUTE_EMAIL, $class, ['view' => $view, 'device' => $name, 'theme' => $theme, 'scenario' => $scenario, 'locale' => $locale]);
        }

        try {
            $email = $this->engine->create($class, $scenario);
            $current['template'] = $this->engine->template($email);
            $current['twig'] = $this->templateSource($current['template']);
            $current['substitutions'] = EmailPreview::substitutions($class);
            $current['subject'] = $this->engine->subject($email);

            $rendered = $this->engine->render($email, $theme);
            // The template engine is of <Html syntax="...">: known once rendered
            $current['syntax'] = $rendered->syntax->value;
            if (isset(self::ENGINES[$current['syntax']])) {
                $file = self::ENGINES[$current['syntax']];
                $current['engineUrl'] = $this->urlGenerator->generate(self::ROUTE_ASSET, ['file' => $file, 'v' => substr((string) md5_file(self::assetFile($file)), 0, 8)]);
            }
            $current['html'] = $rendered->html;
            $current['text'] = $rendered->text;
            $themes = $this->themes();
            $themeName = $rendered->profile->theme ?? $themes->getDefaultName();
            // What the HTML does not hold: the subject, previewSubstitutions(), the dark mode of the theme
            $current['warnings'] = [...$rendered->warnings, ...(new ContentLinter())->lint(
                $rendered->html,
                $rendered->syntax,
                $current['subject'],
                $current['substitutions'],
                $themes->has($themeName) ? $themes->get($themeName)->hasDarkMode() : null,
            )];
            $current['size'] = $rendered->size();
            $current['profile'] = $rendered->profile;
            [$current['preheader'], $current['preheaderFromBody']] = self::preheader($rendered);
            $current['accessibility'] = (new AccessibilityChecker())->check($rendered->html);
            if (null !== $this->compatibility) {
                $issues = $this->compatibility->check($rendered->html);
                $current['compatibility'] = [
                    'issues' => array_map(static fn (CompatibilityIssue $issue): array => [
                        'issue' => $issue,
                        'unsupported' => self::byFamily($issue->unsupported),
                        'partial' => self::byFamily(array_keys($issue->partial), $issue->partial),
                    ], $issues),
                    'clients' => $this->compatibility->clients(),
                    'updated' => $this->compatibility->getData()->updated(),
                ];
            }
            $current['theme'] = $rendered->profile->theme ?? $themes->getDefaultName();
            // The tokens of the theme read one on the other: for every e-mail of the theme, first
            $current['accessibility'] = [...self::themeContrast($themes, $current['theme']), ...$current['accessibility']];
            $current['checks'] = self::checks($current['warnings'], $current['accessibility']);
        } catch (\Throwable $exception) {
            $current['error'] = $exception;
            $current['errorClass'] = $exception::class;
            $current['errorView'] = $this->engine->errorView($exception, $this->projectDirectory, $this->fileLinkFormatter);
        }

        return $this->renderPage($emails, $current);
    }

    /**
     * The template of the e-mail as it is written (the file, not the code after <twig:...> is rewritten), highlighted
     * line by line for the view of the template; null when the engine does not know it.
     *
     * @return array{name: string, path: ?string, link: ?string, code: string, lines: list<string>}|null
     */
    private function templateSource(?string $template): ?array
    {
        if (null === $template || '' === $template) {
            return null;
        }
        try {
            $source = $this->engine->source($template);
        } catch (\Throwable) {
            return null;
        }
        if (null === $source) {
            return null;
        }
        ['path' => $path, 'code' => $code] = $source;
        $code = str_replace(["\r\n", "\r"], "\n", $code);
        $project = null !== $this->projectDirectory ? rtrim($this->projectDirectory, '/').'/' : null;
        $link = null;
        if (null !== $path && null !== $this->fileLinkFormatter && method_exists($this->fileLinkFormatter, 'format')) {
            $formatted = $this->fileLinkFormatter->format($path, 1);
            $link = \is_string($formatted) && '' !== $formatted ? $formatted : null;
        }

        return [
            'name' => $source['name'],
            'path' => null !== $path && null !== $project && str_starts_with($path, $project) ? substr($path, \strlen($project)) : $path,
            'link' => $link,
            'code' => $code,
            'lines' => TemplateCode::lines(CodeHighlighter::highlight(rtrim($code, "\n"), $this->engine->language()), $code, $this->engine->language()),
        ];
    }

    /**
     * @param list<array<string, mixed>> $emails
     * @param array<string, mixed>|null  $current
     */
    private function renderPage(array $emails, ?array $current): string
    {
        // An environment of its own: the page does not depend on the templates and the settings of the application
        $twig = new Environment(new FilesystemLoader(\dirname(__DIR__).'/templates'), ['strict_variables' => true]);

        // In the page itself: the routes of the assets are for the scripts only
        $font = static fn (string $file): string => 'data:font/woff2;base64,'.base64_encode((string) file_get_contents(self::assetFile($file)));

        return $twig->render('page.html.twig', [
            'fonts' => ['Libre Franklin' => $font('libre-franklin.woff2'), 'JetBrains Mono' => $font('jetbrains-mono.woff2')],
            'language' => CodeHighlighter::LABELS[$this->engine->language()] ?? 'Template',
            'help' => $this->engine->help(),
            'emails' => $emails,
            'tree' => self::tree($emails),
            'current' => $current,
            'indexUrl' => $this->urlGenerator->generate(self::ROUTE_INDEX),
        ]);
    }

    /**
     * The folders of the e-mails: #[AsEmail(directory: "Orders/Payments")], or the one of the template, without the
     * folders all of them are in: emails/orders/paid.html.twig and emails/account/welcome.html.twig → orders, account.
     *
     * @param list<array<string, mixed>> $emails
     *
     * @return array{folders: array<string, mixed>, emails: list<array<string, mixed>>, path: string, count: int}
     */
    private static function tree(array $emails): array
    {
        $common = self::commonFolders(array_map(static fn (array $email): string => (string) ($email['directory'] ?? ''), $emails));

        /** @var array{folders: array<string, array<string, mixed>>, emails: list<array<string, mixed>>, path: string, count: int} $root */
        $root = ['folders' => [], 'emails' => [], 'path' => '', 'count' => 0];
        foreach ($emails as $email) {
            $directory = substr((string) ($email['directory'] ?? ''), \strlen($common));
            $node = &$root;
            ++$node['count'];
            $path = '';
            foreach (array_filter(explode('/', trim((string) $directory, '/')), static fn (string $part): bool => '' !== $part) as $folder) {
                $path = ltrim($path.'/'.$folder, '/');
                $node['folders'][$folder] ??= ['folders' => [], 'emails' => [], 'path' => $path, 'count' => 0];
                $node = &$node['folders'][$folder];
                ++$node['count'];
            }
            $node['emails'][] = $email;
            unset($node);
        }

        return self::sortTree($root);
    }

    /**
     * @param array{folders: array<string, mixed>, emails: list<array<string, mixed>>, path: string, count: int} $node
     *
     * @return array{folders: array<string, mixed>, emails: list<array<string, mixed>>, path: string, count: int}
     */
    private static function sortTree(array $node): array
    {
        ksort($node['folders'], \SORT_NATURAL | \SORT_FLAG_CASE);
        $node['folders'] = array_map(self::sortTree(...), $node['folders']);
        usort($node['emails'], static fn (array $a, array $b): int => strnatcasecmp((string) $a['name'], (string) $b['name']));

        return $node;
    }

    /**
     * The folders all the e-mails are in, with the "/" after them: "emails/"; one e-mail keeps its folder.
     *
     * @param list<string> $folders
     */
    private static function commonFolders(array $folders): string
    {
        if (\count($folders) < 2) {
            return '';
        }

        $parts = '' === $folders[0] ? [] : explode('/', $folders[0]);
        foreach ($folders as $folder) {
            $segments = '' === $folder ? [] : explode('/', $folder);
            $same = 0;
            while ($same < \count($parts) && ($segments[$same] ?? null) === $parts[$same]) {
                ++$same;
            }
            $parts = \array_slice($parts, 0, $same);
        }

        return [] !== $parts ? implode('/', $parts).'/' : '';
    }

    /**
     * @param class-string         $class
     * @param array<string, mixed> $parameters
     */
    private function url(string $route, string $class, array $parameters = []): string
    {
        return $this->urlGenerator->generate($route, ['email' => self::id($class), ...array_filter($parameters, static fn (mixed $value): bool => null !== $value)]);
    }

    private function themes(): Themes
    {
        return $this->engine->themes();
    }

    /**
     * ?theme=dark, if it is a theme; null: the one of the e-mail.
     */
    private function theme(Request $request): ?string
    {
        $theme = $request->query->get('theme');

        return \is_string($theme) && $this->themes()->has($theme) ? $theme : null;
    }

    /**
     * ?scenario=Empty cart, if it is one of previewScenarios() of the e-mail; null: previewProps() as it is.
     */
    private function scenario(Request $request, string $class): ?string
    {
        $scenario = $request->query->get('scenario');

        return \is_string($scenario) && \in_array($scenario, EmailPreview::scenarios($class), true) ? $scenario : null;
    }

    private function render(string $class, ?string $theme = null, ?string $scenario = null, ?string $locale = null, bool $traced = false): RenderedEmail|\Throwable
    {
        try {
            return $this->withLocale($locale, fn (): RenderedEmail => $traced && $this->engine instanceof TagTracingEngine
                ? $this->engine->renderTraced($this->engine->create($class, $scenario), $theme)
                : $this->engine->render($this->engine->create($class, $scenario), $theme));
        } catch (\Throwable $exception) {
            return $exception;
        }
    }

    /**
     * ?locale=en, if it is one of the locales of the switch; null: the locale of the application.
     */
    private function locale(Request $request): ?string
    {
        $locale = $request->query->get('locale');

        return null !== $this->translator && \is_string($locale) && \in_array($locale, $this->locales, true) ? $locale : null;
    }

    /**
     * Runs $build with the translator in $locale, then puts its locale back.
     *
     * @template T
     *
     * @param callable(): T $build
     *
     * @return T
     */
    private function withLocale(?string $locale, callable $build): mixed
    {
        if (null === $locale || null === $this->translator) {
            return $build();
        }

        $previous = $this->translator->getLocale();
        $this->translator->setLocale($locale);
        try {
            return $build();
        } finally {
            $this->translator->setLocale($previous);
        }
    }

    /**
     * @return string the class, or the id of a template
     */
    private function find(string $id): string
    {
        foreach ($this->engine->emails() as $class) {
            if (self::id($class) === $id) {
                return $class;
            }
        }

        throw new NotFoundHttpException(\sprintf('E-mail "%s" is not found.', $id));
    }

    /**
     * The warnings of the mail clients and of the accessibility by level, the errors first. What both of them say is
     * said once: an image without alt.
     *
     * @param list<EmailWarning> $warnings
     * @param list<EmailWarning> $accessibility
     *
     * @return array<string, list<EmailWarning>>
     */
    private static function checks(array $warnings, array $accessibility): array
    {
        $levels = [EmailWarning::ERROR => [], EmailWarning::WARNING => [], EmailWarning::INFO => []];
        $alt = static fn (EmailWarning $warning): bool => str_starts_with($warning->message, 'An image without alt');
        if ([] !== array_filter($accessibility, $alt)) {
            $warnings = array_filter($warnings, static fn (EmailWarning $warning): bool => !$alt($warning));
        }
        foreach ([...$warnings, ...$accessibility] as $warning) {
            $levels[$warning->level][] = $warning;
        }

        return array_filter($levels);
    }

    /**
     * "Gmail · iOS", "Gmail · Android" → Gmail: [platforms: "iOS, Android", notes: "..."].
     *
     * @param list<string>          $clients
     * @param array<string, string> $notes   client → note
     *
     * @return array<string, array{platforms: string, short: string, notes: string}>
     */
    private static function byFamily(array $clients, array $notes = []): array
    {
        $families = [];
        foreach ($clients as $client) {
            [$family, $platform] = array_pad(explode(' · ', $client, 2), 2, '');
            $families[$family]['platforms'][] = $platform;
            if ('' !== ($notes[$client] ?? '')) {
                $families[$family]['notes'][$platform.': '.$notes[$client]] = true;
            }
        }

        // Short, for a label: "Desktop Webmail" → "web"
        $short = ['Desktop Webmail' => 'web', 'Mobile Webmail' => 'mobile web', 'Webmail' => 'web', 'Outlook.com' => 'web', 'Windows Mail' => 'Win Mail', 'Windows' => 'Win', 'macOS' => 'mac', 'Desktop' => 'desktop'];

        return array_map(static fn (array $family): array => [
            'platforms' => implode(', ', array_filter($family['platforms'])),
            'short' => implode(', ', array_unique(array_map(static fn (string $platform): string => $short[$platform] ?? $platform, array_filter($family['platforms'])))),
            'notes' => implode("\n", array_keys($family['notes'] ?? [])),
        ], $families);
    }

    /**
     * The text a mail client shows next to the subject: of <twig:Preview> without its invisible padding, or the
     * beginning of the text version.
     *
     * @return array{string, bool} the text, whether it is the beginning of the e-mail
     */
    private static function preheader(RenderedEmail $rendered): array
    {
        $clean = static fn (string $text): string => trim((string) preg_replace(
            ['/[\x{00A0}\x{200B}-\x{200D}\x{FEFF}\x{034F}\x{2007}\x{00AD}]+/u', '/\s+/u'],
            [' ', ' '],
            html_entity_decode(strip_tags($text), \ENT_QUOTES | \ENT_HTML5, 'UTF-8'),
        ));

        if (1 === preg_match('#<div[^>]*class="[^"]*\blp-preview\b[^"]*"[^>]*>(.*?)</div>#s', $rendered->html, $match)) {
            $text = $clean($match[1]);
            if ('' !== $text) {
                return [$text, false];
            }
        }

        return [mb_substr($clean($rendered->text), 0, 200), true];
    }

    private static function shortName(string $class): string
    {
        if (TemplateEmail::is($class)) {
            return (string) preg_replace(TemplateEmail::SUFFIX, '', basename(TemplateEmail::templateOf($class)));
        }
        $position = strrpos($class, '\\');

        // They all are e-mails: WelcomeEmail is Welcome
        return (string) preg_replace('/(?<=.)Email$/', '', false === $position ? $class : substr($class, $position + 1));
    }

    private static function namespaceOf(string $class): string
    {
        if (TemplateEmail::is($class)) {
            return 'Templates';
        }
        $position = strrpos($class, '\\');

        return false === $position ? '' : substr($class, 0, $position);
    }

    private static function assetFile(string $file): string
    {
        return \dirname(__DIR__).'/assets/'.$file;
    }

    /**
     * @return list<EmailWarning>
     */
    private static function themeContrast(Themes $themes, string $name): array
    {
        if (!$themes->has($name)) {
            return [];
        }

        return array_map(static fn (array $issue): EmailWarning => new EmailWarning(
            $issue['error'] ? EmailWarning::ERROR : EmailWarning::WARNING,
            \sprintf(
                'Theme "%s"%s: %s on %s is %s:1, %s; AA needs 4.5:1',
                $name,
                $issue['dark'] ? ', dark mode' : '',
                $issue['text'],
                $issue['background'],
                rtrim(rtrim(number_format($issue['ratio'], 2, '.', ''), '0'), '.'),
                $issue['description'],
            ),
            \sprintf('Change %2$s-%3$s or %2$s-%4$s of the theme "%1$s": every e-mail of the theme has it.', $name, $issue['dark'] ? 'the dark --color' : '--color', $issue['text'], $issue['background']),
        ), ThemeChecker::contrastIssues($themes->get($name)));
    }
}
