<?php

namespace Typefoundry\Letterpress\Preview;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Typefoundry\Letterpress\Email\EmailPreview;
use Typefoundry\Letterpress\Email\TemplateEmail;

/**
 * Writes the e-mails as static HTML files, built with the data of their previewProps(): for a template editor of
 * a mailing service, a review, a test in Litmus or Email on Acid. As "email export" of React Email.
 */
#[AsCommand(name: 'letterpress:export', description: 'Writes the e-mails as static HTML (and text) files')]
final class ExportCommand extends Command
{
    public function __construct(
        private readonly PreviewEngine $engine,
        private readonly string $projectDirectory,
        private readonly string $defaultDirectory = 'var/email-export',
    ) {
        parent::__construct();
    }

    /**
     * OrderPaidEmail of a class; black-friday of a template alone.
     */
    private static function nameOf(string $class): string
    {
        return TemplateEmail::is($class)
            ? (string) preg_replace(TemplateEmail::SUFFIX, '', basename(TemplateEmail::templateOf($class)))
            : substr((string) strrchr('\\'.$class, '\\'), 1);
    }

    protected function configure(): void
    {
        $this
            ->addArgument('directory', InputArgument::OPTIONAL, 'Where to write the files, relative to the project', $this->defaultDirectory)
            ->addOption('only', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Only these e-mails: the class or its short name (OrderPaidEmail)')
            ->addOption('theme', null, InputOption::VALUE_REQUIRED, 'Build them in this theme instead of their own one')
            ->addOption('all-themes', null, InputOption::VALUE_NONE, 'Build each e-mail in each theme: OrderPaidEmail.night.html')
            ->addOption('no-text', null, InputOption::VALUE_NONE, 'Do not write the text versions (.txt)')
            ->addOption('scenarios', null, InputOption::VALUE_NONE, 'Build each scenario of previewScenarios() too: OrderPaidEmail.empty-cart.html')
            ->setHelp(<<<HELP
                The <info>%command.name%</info> command builds every e-mail with the
                data of its static <comment>previewProps()</comment>, as the preview does, and writes the HTML ready to send:
                inlined CSS, Outlook code, minified. The folders are the ones of the preview:

                  <info>php %command.full_name%</info>
                  <info>php %command.full_name% public/emails --only=OrderPaidEmail --all-themes</info>

                    {$this->defaultDirectory}/Orders/OrderPaidEmail.html
                    {$this->defaultDirectory}/Orders/OrderPaidEmail.txt
                HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $directory = $this->projectDirectory.'/'.trim((string) $input->getArgument('directory'), '/');
        $themes = $this->engine->themes();

        /** @var list<string> $only */
        $only = $input->getOption('only');
        // The classes, then the templates alone: --only="promo/sale.html.twig"
        $all = $this->engine->emails();
        $emails = array_values(array_filter($all, static fn (string $class): bool => [] === $only
            || \in_array($class, $only, true)
            || \in_array(self::nameOf($class), $only, true)
            || (TemplateEmail::is($class) && \in_array(TemplateEmail::templateOf($class), $only, true))));
        if ([] === $emails) {
            $io->warning([] === $all ? strip_tags($this->engine->help()) : 'No e-mail matches --only.');

            return Command::FAILURE;
        }

        $theme = $input->getOption('theme');
        if (null !== $theme && !$themes->has((string) $theme)) {
            $io->error(\sprintf('No theme "%s": %s.', $theme, implode(', ', $themes->names())));

            return Command::INVALID;
        }
        /** @var list<?string> $buildThemes null: the theme of the e-mail */
        $buildThemes = $input->getOption('all-themes') ? $themes->names() : [null !== $theme ? (string) $theme : null];

        $rows = [];
        $failed = 0;
        foreach ($emails as $class) {
            $name = self::nameOf($class);
            if (!$this->engine->hasPreview($class)) {
                $rows[] = [$name, '—', '', '<comment>skipped: no previewProps(), implement EmailPreviewInterface</comment>'];

                continue;
            }
            $folder = $this->engine->folder($class);
            /** @var list<?string> $scenarios null: the data of previewProps() */
            $scenarios = [null, ...($input->getOption('scenarios') ? EmailPreview::scenarios($class) : [])];
            foreach ($buildThemes as $buildTheme) {
                foreach ($scenarios as $scenario) {
                    $file = $directory.'/'.(null !== $folder && '' !== $folder ? trim($folder, '/').'/' : '').$name
                        .(\count($buildThemes) > 1 ? '.'.$buildTheme : '')
                        .(null !== $scenario ? '.'.self::slug($scenario) : '');
                    try {
                        $rendered = $this->engine->render($this->engine->create($class, $scenario), $buildTheme);
                    } catch (\Throwable $exception) {
                        ++$failed;
                        $rows[] = [$name.(null !== $scenario ? ' <info>'.$scenario.'</info>' : ''), '—', '', '<error>'.$exception->getMessage().'</error>'];

                        continue;
                    }

                    if (!is_dir(\dirname($file)) && !mkdir(\dirname($file), 0o777, true) && !is_dir(\dirname($file))) {
                        throw new \RuntimeException(\sprintf('Cannot create "%s".', \dirname($file)));
                    }
                    file_put_contents($file.'.html', $rendered->html);
                    if (!$input->getOption('no-text')) {
                        file_put_contents($file.'.txt', $rendered->text);
                    }

                    $problems = \count(array_filter($rendered->warnings, static fn ($warning): bool => 'info' !== $warning->level));
                    $rows[] = [
                        $name.(null !== $buildTheme ? ' <comment>'.$buildTheme.'</comment>' : '').(null !== $scenario ? ' <info>'.$scenario.'</info>' : ''),
                        substr($file, \strlen($this->projectDirectory) + 1).'.html',
                        \sprintf('%.1f KB', $rendered->size() / 1024),
                        0 === $problems ? '<info>OK</info>' : \sprintf('<comment>%d to check in the preview</comment>', $problems),
                    ];
                }
            }
        }

        $io->table(['E-mail', 'File', 'Size', 'Checks'], $rows);
        if ($failed > 0) {
            $io->error(\sprintf('%d e-mail(s) failed to build.', $failed));

            return Command::FAILURE;
        }
        $io->success(\sprintf('Exported to %s', substr($directory, \strlen($this->projectDirectory) + 1)));

        return Command::SUCCESS;
    }

    /** "Empty cart" → "empty-cart" */
    private static function slug(string $name): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-') ?: 'scenario';
    }
}
