<?php

declare(strict_types=1);

namespace NolvikoExt\Points;

use Nolviko\Core\Http\ErrorResponder;
use Nolviko\Core\Http\InstallerPage;
use Nolviko\Core\Http\RouteHandler;
use Nolviko\Core\Locale\MessageTranslator;
use Nolviko\Core\Routing\CoreRoutes;
use Nolviko\Core\Routing\Router;
use Nolviko\Core\Session\CsrfTokens;
use Nolviko\Core\Session\Session;
use Nolviko\Core\View\SafeHtml;
use Nolviko\Core\View\TemplateRenderer;
use Nolviko\Modules\Admin\Http\AdminNavigation;
use Nolviko\Modules\Admin\Http\AdminSession;
use Nolviko\Modules\Admin\Infrastructure\DbalAdminAudit;
use Nolviko\Modules\Forums\Domain\ForumRepository;
use Nolviko\Modules\Forums\Http\ForumOptions;
use Nolviko\Modules\Permissions\Domain\ForumVisibility;
use Nolviko\Modules\Permissions\Domain\SubjectPermissions;
use Nolviko\Modules\Users\Http\RequestSubject;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * The settings page (2026-12-03). Administrators only, with a password confirmation from the last 15 minutes; every
 * save is audited.
 */
final class AdminHandler implements RouteHandler
{
    public const ROUTE = 'nolviko.points.admin';

    private const FLASH = '_nolviko_points_notice';

    public function __construct(
        private readonly MessageTranslator $translator,
        private readonly TemplateRenderer $views,
        private readonly RequestSubject $subjects,
        private readonly AdminSession $admin,
        private readonly CsrfTokens $csrf,
        private readonly Router $router,
        private readonly Session $session,
        private readonly DbalAdminAudit $audit,
        private readonly ErrorResponder $errors,
        private readonly Settings $settings,
        private readonly ForumRepository $forums,
        private readonly ForumVisibility $visibility,
    ) {
    }

    public function handle(Request $request, array $parameters): Response
    {
        $subject = $this->subjects->of($request);
        if ($subject->userId === null || !$subject->allows('admin.access')) {
            return $subject->userId === null
                ? InstallerPage::redirect($this->router->generate(CoreRoutes::LOGIN)) : $this->errors->denied();
        }

        $error = null;
        if ($request->isMethod('POST')) {
            if (!$this->admin->isFresh()) {
                $error = $this->text('reauth');
            } else {
                try {
                    $this->settings->save($request->request->all());
                    $this->audit->record((int) $subject->userId, 'nolviko.points.saved');
                    $this->session->set(self::FLASH, $this->text('saved'));

                    return InstallerPage::redirect($this->router->generate(self::ROUTE));
                } catch (Throwable) {
                    $error = $this->text('error_failed');
                }
            }
        }

        $notice = $this->session->get(self::FLASH);
        $this->session->remove(self::FLASH);
        $html = $this->views->render('extensions/admin_page.twig', [
            'title' => $this->text('title'),
            'nav' => AdminNavigation::items($this->router, $this->translator, CoreRoutes::ADMIN_EXTENSIONS),
            'body' => new SafeHtml($this->body($subject, is_string($notice) ? $notice : null, $error)),
        ]);

        return new Response($html, $error === null ? 200 : 422, [
            'Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'no-store, private',
        ]);
    }

    private function body(SubjectPermissions $subject, ?string $notice, ?string $error): string
    {
        $data = $this->settings->data();
        $fresh = $this->admin->isFresh();
        $html = ($notice === null ? '' : '<p role="status">' . $this->e($notice) . '</p>')
            . ($error === null ? '' : '<p role="alert">' . $this->e($error) . '</p>')
            . ($fresh ? '' : '<p>' . $this->e($this->text('reauth')) . ' <a href="'
                . $this->e($this->router->generate(CoreRoutes::ADMIN_REAUTH)) . '">'
                . $this->e($this->translator->translate('admin.reauth.title')) . '</a></p>')
            . '<p class="meta">' . $this->e($this->text('help')) . '</p>'
            . '<form method="post" action="' . $this->e($this->router->generate(self::ROUTE))
            . '" class="panel panel-pad stack"><input type="hidden" name="' . $this->e(CsrfTokens::FIELD) . '" value="'
            . $this->e($this->csrf->token()) . '">';
        foreach (Settings::FIELDS as $name => $field) {
            $label = $this->e($this->text('field_' . $name));
            $hint = $this->translator->has('nolviko.points.hint_' . $name)
                ? '<span class="hint">' . $this->e($this->text('hint_' . $name)) . '</span>' : '';
            $value = $data[$name] ?? '';
            $html .= match ($field[0]) {
                'bool' => '<p><label><input type="checkbox" name="' . $name . '" value="1"'
                    . ($value === true ? ' checked' : '') . '> ' . $label . '</label>' . $hint . '</p>',
                'int' => '<p><label for="f-' . $name . '">' . $label . '</label><input id="f-' . $name
                    . '" type="number" name="' . $name . '" min="' . $field[2] . '" max="' . $field[3]
                    . '" value="' . (int) $value . '">' . $hint . '</p>',
                'secret' => '<p><label for="f-' . $name . '">' . $label . '</label><input id="f-' . $name
                    . '" type="password" autocomplete="off" name="' . $name . '" maxlength="200" placeholder="'
                    . $this->e($value === '' ? '' : '••••••••') . '">' . $hint . '</p>',
                default => '<p><label for="f-' . $name . '">' . $label . '</label><input id="f-' . $name
                    . '" type="text" name="' . $name . '" maxlength="500" value="' . $this->e((string) $value) . '">'
                    . $hint . '</p>',
            };
        }

        $html .= '<p><label for="f-forums">' . $this->e($this->text('field_forums'))
            . '</label><select id="f-forums" name="forums[]" multiple size="8">';
        foreach (ForumOptions::readable($this->forums, $this->visibility->readable($subject)) as $forum) {
            $html .= '<option value="' . $forum['id'] . '"' . ($forum['selectable'] ? '' : ' disabled')
                . (in_array($forum['id'], $data['forums'], true) ? ' selected' : '') . '>'
                . $this->e($forum['label']) . '</option>';
        }
        $html .= '</select><span class="hint">' . $this->e($this->text('hint_forums')) . '</span></p>';

        return $html . '<p><button type="submit"' . ($fresh ? '' : ' disabled') . '>' . $this->e($this->text('save'))
            . '</button></p></form>';
    }

    private function text(string $key): string
    {
        return $this->translator->translate('nolviko.points.' . $key);
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
