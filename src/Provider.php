<?php

declare(strict_types=1);

/*
 * Nolviko Points and ranking extension (2026-12-03, PLG-14): points for activity, on profiles and in a ranking. No
 * currency: points cannot be spent or given (extension API 1.5.0, task() and the slot user.profile.after).
 */

use Doctrine\DBAL\Connection;
use NolvikoExt\Points\AdminHandler;
use NolvikoExt\Points\Points;
use NolvikoExt\Points\Ranking;
use NolvikoExt\Points\RankingHandler;
use NolvikoExt\Points\Settings;
use Nolviko\Core\Cache\CacheFactory;
use Nolviko\Core\Container\Lazy;
use Nolviko\Core\Extensions\ExtensionContext;
use Nolviko\Core\Extensions\ExtensionProvider;
use Nolviko\Core\Extensions\ExtensionTask;
use Nolviko\Core\Http\ErrorResponder;
use Nolviko\Core\Locale\LocaleFormatter;
use Nolviko\Core\Locale\MessageTranslator;
use Nolviko\Core\Routing\RouteDefinition;
use Nolviko\Core\Routing\Router;
use Nolviko\Core\Session\CsrfTokens;
use Nolviko\Core\Session\Session;
use Nolviko\Core\Settings\SiteSettings;
use Nolviko\Core\View\SafeHtml;
use Nolviko\Core\View\TemplateRenderer;
use Nolviko\Modules\Admin\Http\AdminSession;
use Nolviko\Modules\Admin\Infrastructure\DbalAdminAudit;
use Nolviko\Modules\Forums\Domain\ForumRepository;
use Nolviko\Modules\Permissions\Domain\ForumVisibility;
use Nolviko\Modules\Permissions\Domain\PermissionDefinition;
use Nolviko\Modules\Permissions\Domain\PermissionType;
use Nolviko\Modules\Users\Http\RequestSubject;

require_once __DIR__ . '/Settings.php';
require_once __DIR__ . '/Points.php';
require_once __DIR__ . '/Ranking.php';
require_once __DIR__ . '/RankingHandler.php';
require_once __DIR__ . '/AdminHandler.php';

return new class implements ExtensionProvider {
    public function register(ExtensionContext $context): void
    {
        $directory = $context->storage();
        $settings = new Settings($directory);
        $context->service(
            'nolviko.points.points',
            static fn(Connection $db): Points => new Points($db, $settings->data()),
            [Connection::class],
        );
        $context->task(static function (ExtensionTask $task) use ($directory): void {
            $data = (new Settings($directory))->data();
            $version = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
            (new Ranking($directory))->walk(new Points($task->db, $data), $version, time(), $task->deadline);
        });
        $this->profile($context, $settings);
        $this->menu($context, $settings);
        $context->permission(new PermissionDefinition('nolviko.points.view', PermissionType::Bool, default: true));
        $context->route(
            new RouteDefinition(RankingHandler::ROUTE, RankingHandler::PATH, ['GET']),
            'nolviko.points.view',
            static fn(
                MessageTranslator $translator,
                TemplateRenderer $views,
                RequestSubject $subjects,
                Router $router,
                LocaleFormatter $formatter,
                ErrorResponder $errors,
                SiteSettings $site,
                Closure $points,
            ): RankingHandler => new RankingHandler(
                $translator,
                $views,
                $subjects,
                $router,
                $formatter,
                $errors,
                $site,
                $settings,
                new Ranking($directory),
                $points,
            ),
            [MessageTranslator::class, TemplateRenderer::class, RequestSubject::class, Router::class,
                LocaleFormatter::class, ErrorResponder::class, SiteSettings::class,
                new Lazy('nolviko.points.points')],
        );
        $context->permission(new PermissionDefinition('nolviko.points.manage', PermissionType::Bool, default: true));
        $context->route(
            new RouteDefinition(
                AdminHandler::ROUTE,
                '/ext/nolviko/points/admin',
                ['GET', 'POST'],
                requiresHttps: true,
            ),
            'nolviko.points.manage',
            static fn(
                MessageTranslator $translator,
                TemplateRenderer $views,
                RequestSubject $subjects,
                AdminSession $admin,
                CsrfTokens $csrf,
                Router $router,
                Session $session,
                Connection $db,
                ErrorResponder $errors,
                ForumRepository $forums,
                ForumVisibility $visibility,
            ): AdminHandler => new AdminHandler(
                $translator,
                $views,
                $subjects,
                $admin,
                $csrf,
                $router,
                $session,
                new DbalAdminAudit($db),
                $errors,
                new Settings($directory),
                $forums,
                $visibility,
            ),
            [
                MessageTranslator::class, TemplateRenderer::class, RequestSubject::class, AdminSession::class,
                CsrfTokens::class, Router::class, Session::class, Connection::class, ErrorResponder::class,
                ForumRepository::class, ForumVisibility::class,
            ],
        );
        $context->adminPage(AdminHandler::ROUTE);
    }

    private function profile(ExtensionContext $context, Settings $settings): void
    {
        if ($settings->data()['profile'] !== true) {
            return;
        }
        $context->service(
            'nolviko.points.profile',
            static fn(
                Closure $points,
                CacheFactory $caches,
                MessageTranslator $translator,
            ): Closure => static function (int $user) use ($points, $caches, $translator, $settings): SafeHtml {
                $key = 'user-' . $user . '-' . hash('xxh3', json_encode($settings->data(), JSON_THROW_ON_ERROR));
                $value = $caches->namespace('points')->remember(
                    $key,
                    300,
                    static fn(): array => $points()->of([$user], time())[$user],
                );
                $text = $translator->translate('nolviko.points.profile', ['total' => (int) $value['total'],
                    'recent' => (int) $value['recent']]);

                return new SafeHtml('<p class="panel panel-pad">'
                    . htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>');
            },
            [new Lazy('nolviko.points.points'), CacheFactory::class, MessageTranslator::class],
        );
        $profile = $context->lazy('nolviko.points.profile');
        $context->slot('user.profile.after', static function (array $slot) use ($profile): SafeHtml {
            try {
                return $profile()((int) $slot['user']);
            } catch (Throwable) {
                return new SafeHtml('');
            }
        }, true);
    }

    private function menu(ExtensionContext $context, Settings $settings): void
    {
        if ($settings->data()['menu'] !== true) {
            return;
        }
        $context->service(
            'nolviko.points.menu',
            static fn(Router $router, MessageTranslator $translator): Closure => static fn(array $items): array => [
                ...$items,
                ['id' => 'points', 'label' => $translator->translate('nolviko.points.menu'),
                    'url' => $router->generate(RankingHandler::ROUTE), 'children' => []],
            ],
            [Router::class, MessageTranslator::class],
        );
        $menu = $context->lazy('nolviko.points.menu');
        $context->menu(static fn(array $items): array => $menu()($items));
    }
};
