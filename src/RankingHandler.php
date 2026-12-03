<?php

declare(strict_types=1);

namespace NolvikoExt\Points;

use Closure;
use DateTimeImmutable;
use Nolviko\Core\Http\ErrorResponder;
use Nolviko\Core\Http\InstallerPage;
use Nolviko\Core\Http\RouteHandler;
use Nolviko\Core\Locale\LocaleFormatter;
use Nolviko\Core\Locale\MessageTranslator;
use Nolviko\Core\Routing\CoreRoutes;
use Nolviko\Core\Routing\Router;
use Nolviko\Core\Settings\SiteSettings;
use Nolviko\Core\View\SafeHtml;
use Nolviko\Core\View\TemplateRenderer;
use Nolviko\Modules\Threads\Domain\CreateThread;
use Nolviko\Modules\Users\Http\RequestSubject;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** The ranking page, for whoever may see the member list: all time or the last 30 days. */
final class RankingHandler implements RouteHandler
{
    public const ROUTE = 'nolviko.points.ranking';

    public const PATH = '/ext/nolviko/points/ranking';

    /** @param Closure(): Points $points */
    public function __construct(
        private readonly MessageTranslator $translator,
        private readonly TemplateRenderer $views,
        private readonly RequestSubject $subjects,
        private readonly Router $router,
        private readonly LocaleFormatter $formatter,
        private readonly ErrorResponder $errors,
        private readonly SiteSettings $site,
        private readonly Settings $settings,
        private readonly Ranking $ranking,
        private readonly Closure $points,
    ) {
    }

    public function handle(Request $request, array $parameters): Response
    {
        $subject = $this->subjects->of($request);
        if ($subject->userId === null && $this->site->get('members.guest_list') === 'off') {
            return InstallerPage::redirect($this->router->generate(CoreRoutes::LOGIN));
        }
        if ($subject->userId !== null && !$subject->allows('user.directory.view')) {
            return $this->errors->denied();
        }
        $list = ($request->query->all()['period'] ?? null) === 'recent' ? 'recent' : 'total';
        $now = time();
        $shown = $this->ranking->shown();
        $points = ($this->points)();
        // Names are read now, so members who were banned or removed since the last walk do not appear.
        $names = $points->names(array_keys($shown[$list]), $now);
        $rows = array_slice(array_intersect_key($shown[$list], $names), 0, (int) $this->settings->data()['size'], true);
        $own = $subject->userId === null ? null : $points->of([$subject->userId], $now)[$subject->userId][$list];
        $html = $this->views->render('extensions/page.twig', [
            'title' => $this->text('ranking'),
            'wide' => true,
            'body' => new SafeHtml($this->body($list, $rows, $names, $own, $subject->userId, $shown['at'])),
        ]);

        return new Response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'private, no-cache',
        ]);
    }

    /**
     * @param array<int, int> $rows
     * @param array<int, string> $names
     */
    private function body(string $list, array $rows, array $names, ?int $own, ?int $userId, int $at): string
    {
        $html = '<nav aria-label="' . $this->e($this->text('period')) . '" class="row">';
        foreach (['total' => 'period_total', 'recent' => 'period_recent'] as $name => $label) {
            $html .= '<a class="btn btn-s" href="' . $this->e($this->router->generate(self::ROUTE))
                . ($name === 'recent' ? '?period=recent' : '') . '"' . ($name === $list ? ' aria-current="page"' : '')
                . '>' . $this->e($this->text($label)) . '</a> ';
        }
        $html .= '</nav>' . ($own === null ? '' : '<p>' . $this->e($this->number('own', $own)) . '</p>');
        if ($rows === []) {
            return $html . '<div class="panel empty"><p>' . $this->e($this->text('empty')) . '</p></div>'
                . $this->explanation();
        }
        $html .= '<div class="table-wrap"><table><thead><tr><th scope="col">' . $this->e($this->text('col_place'))
            . '</th><th scope="col">' . $this->e($this->text('col_member')) . '</th><th scope="col">'
            . $this->e($this->text('col_points')) . '</th></tr></thead><tbody>';
        $place = 0;
        $shownPlace = 0;
        $last = null;
        foreach ($rows as $user => $value) {
            ++$place;
            // Equal points share a place.
            $shownPlace = $value === $last ? $shownPlace : $place;
            $last = $value;
            $url = $this->router->generate(
                CoreRoutes::MEMBER_SHOW,
                ['slug' => CreateThread::slug($names[$user]), 'user' => (string) $user],
            );
            $html .= '<tr><td>' . $this->formatter->number($shownPlace) . '</td><td><a href="' . $this->e($url)
                . '"><bdi>' . ($user === $userId ? '<b>' . $this->e($names[$user]) . '</b>' : $this->e($names[$user]))
                . '</bdi></a></td><td>' . $this->formatter->number($value) . '</td></tr>';
        }

        return $html . '</tbody></table></div><p class="meta">' . $this->e($this->translator->translate(
            'nolviko.points.updated',
            ['date' => $this->formatter->dateTime(new DateTimeImmutable('@' . $at))],
        )) . '</p>' . $this->explanation();
    }

    private function explanation(): string
    {
        $html = '';
        $labels = ['thread' => 'per_thread', 'reply' => 'per_reply', 'reaction' => 'per_reaction',
            'solution' => 'per_solution'];
        foreach ($labels as $name => $label) {
            $value = (int) $this->settings->data()[$name];
            $html .= $value === 0 ? '' : '<li>' . $this->e($this->number($label, $value)) . '</li>';
        }

        return '<h2>' . $this->e($this->text('how')) . '</h2><ul>' . $html . '</ul>';
    }

    private function number(string $key, int $count): string
    {
        return $this->translator->translate('nolviko.points.' . $key, ['count' => $count]);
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
