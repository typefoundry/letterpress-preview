<?php

namespace Typefoundry\Letterpress\Preview\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Typefoundry\Letterpress\Preview\EmailPreviewController;
use Typefoundry\Letterpress\Preview\ExportCommand;
use Typefoundry\Letterpress\Preview\Tests\Fixtures\PlainEngine;

final class EmailPreviewControllerTest extends TestCase
{
    public function testThePagesOfAnyEngine(): void
    {
        $controller = $this->controller(new PlainEngine());

        self::assertStringContainsString('order', (string) $controller->index()->getContent());

        $id = EmailPreviewController::id('template:emails/order');
        $page = (string) $controller->email(new Request(), $id)->getContent();
        self::assertStringContainsString('data-tooltip="The Blade template (5)"', $page);
        self::assertStringContainsString('Order of Ann', $page);
        self::assertStringContainsString('<p>Hi, Ann</p>', (string) $controller->html(new Request(), $id)->getContent());

        $this->expectException(NotFoundHttpException::class);
        $controller->html(new Request(), 'no.such.email');
    }

    public function testWithoutEmails(): void
    {
        self::assertStringContainsString('Add a <b>view</b>.', (string) $this->controller(new PlainEngine([]))->index()->getContent());
    }

    public function testThePreviewTextIsTheOneOfThePreviewComponent(): void
    {
        $id = EmailPreviewController::id('template:emails/order');

        $page = (string) $this->controller(new PlainEngine())->email(new Request(), $id)->getContent();
        self::assertStringContainsString('No <code>&lt;Preview&gt;</code>', $page);

        // As the component Preview of the core writes it
        $html = '<div class="lp-preview" style="display: none;" data-skip-in-text="true">Your order is ready<div>&#8199;&#847;</div></div><p>Hi, Ann</p>';
        $page = (string) $this->controller(new PlainEngine(html: $html))->email(new Request(), $id)->getContent();
        self::assertStringNotContainsString('No <code>&lt;Preview&gt;</code>', $page);
        self::assertStringContainsString('<span data-preheader>Your order is ready</span>', $page);
    }

    public function testExport(): void
    {
        $directory = sys_get_temp_dir().'/letterpress-export-'.bin2hex(random_bytes(4));
        $tester = new CommandTester(new ExportCommand(new PlainEngine(), $directory));
        try {
            self::assertSame(0, $tester->execute(['directory' => 'out']), $tester->getDisplay());
            self::assertStringEqualsFile($directory.'/out/emails/order.html', '<p>Hi, Ann</p>');
        } finally {
            exec('rm -rf '.escapeshellarg($directory));
        }
    }

    private function controller(PlainEngine $engine): EmailPreviewController
    {
        $routes = new RouteCollection();
        foreach ((new \ReflectionClass(EmailPreviewController::class))->getConstants() as $name => $route) {
            if (str_starts_with($name, 'ROUTE_') && \is_string($route)) {
                $routes->add($route, new Route('/'.$route));
            }
        }

        return new EmailPreviewController($engine, new UrlGenerator($routes, new RequestContext()));
    }
}
