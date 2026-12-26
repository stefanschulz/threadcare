<?php

declare(strict_types=1);

namespace ThreadCare\Web;

use ThreadCare\Activity\Activity;
use ThreadCare\Security\SourceChoice;

/** System > Vulnerabilities: which services are asked. */
final class SourcesPage
{
    public function __construct(private readonly string $data, private readonly Request $request, private readonly string $csrf, private readonly Activity $activity)
    {
    }

    public function handle(): Response
    {
        if (!$this->request->isPost()) {
            return $this->page('', 200);
        }
        $chosen = array_values(array_filter(array_keys(SourceChoice::SERVICES), fn (string $service): bool => $this->request->post($service) === '1'));
        SourceChoice::save($this->data, $chosen);
        $this->activity->record('system.sources', 'admin', $this->request->remoteAddress, ['sources' => $chosen === [] ? 'none' : strtoupper(implode(' and ', $chosen))]);

        return $this->page('Saved.', 200);
    }

    private function page(string $ok, int $status): Response
    {
        $chosen = SourceChoice::load($this->data);
        $boxes = '';
        foreach (SourceChoice::SERVICES as $service => $name) {
            $boxes .= '<label class="check"><input type="checkbox" name="' . $service . '" value="1"' . (in_array($service, $chosen, true) ? ' checked' : '') . '> ' . Html::e($name) . '</label>';
        }
        $body = Html::systemTabs('vulnerabilities') . Html::notice($ok, 'ok')
            . '<p>Where ThreadCare looks up known vulnerabilities. Both carry the same records of Joomla and Wordfence, so one is enough; with both, one bridges the gaps of the other, and a vulnerability is still listed once. Nothing about your sites is sent. With none, nothing is looked up, and what is known stays as it is.</p>'
            . '<form method="post" action="?page=system&amp;part=vulnerabilities">' . Html::token($this->csrf) . $boxes . '<button>Save</button></form>'
            // the American service asks to be named, where it is used
            . (in_array('nvd', $chosen, true) ? '<p class="hint">This product uses data from the NVD API but is not endorsed or certified by the NVD.</p>' : '');

        return Html::page('System', $body, $this->csrf, $status, true, 'system');
    }
}
