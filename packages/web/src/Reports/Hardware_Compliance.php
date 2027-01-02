<?php
/**
 * Hardware compliance report and profile editor.
 *
 * PHP version 7.4+
 */

namespace FOG\Reports;

use FOG\Auth\Authorization;
use FOG\Auth\CSRF;
use FOG\Base\Page;
use FOG\Pages\ReportManagement;
use FOG\Router\RouteProblem;
use FOG\Util\HardwareCompliance;
use FOG\Util\HardwareComplianceRules;

/**
 * Hardware compliance report and profile editor.
 */
class Hardware_Compliance extends ReportManagement
{
    const PER_PAGE = 50;

    public static function url(array $query = []): string
    {
        return '?' . http_build_query(['node' => 'report', 'sub' => 'file', 'f' => base64_encode('hardware compliance')] + $query);
    }

    public function file(): void
    {
        try {
            $this->showCompliance();
        } catch (\Exception $error) {
            throw self::pageError($error);
        }
    }

    private function showCompliance(): void
    {
        Authorization::assertPermission('host.view');
        $this->title = self::reportTitle();
        $view = self::input(INPUT_GET, 'view');
        $filters = self::filters();
        if ('profiles' === $view) {
            $this->profiles($filters);
            return;
        }
        if ('csv' === self::input(INPUT_GET, 'format')) {
            $this->writeCsv($filters);
            return;
        }
        $requested = self::integer(INPUT_GET, 'page', 1);
        $hosts = [];
        $lastPage = [];
        $count = 0;
        HardwareCompliance::eachReportedHost($filters, static function (array $host) use ($requested, &$hosts, &$lastPage, &$count): void {
            $page = intdiv($count, self::PER_PAGE) + 1;
            if ($page === $requested) {
                $hosts[] = $host;
            }
            if (0 === $count % self::PER_PAGE) {
                $lastPage = [];
            }
            $lastPage[] = $host;
            ++$count;
        });
        $pages = max(1, (int)ceil($count / self::PER_PAGE));
        echo '<h2>' . \Initiator::e($this->title) . '</h2>';
        echo '<p>' . \Initiator::e(_('This report evaluates visible assignments. FOS usable RAM can be lower than installed RAM. Historical imaging link speed describes the link during imaging.')) . '</p>';
        echo '<p><a href="' . \Initiator::e(self::url(['view' => 'profiles', 'group' => $filters['group'], 'age' => $filters['age']])) . '">'
            . \Initiator::e(_('Hardware compliance profiles')) . '</a></p>';
        $this->filterForm($filters);
        echo '<p><a class="btn btn-primary" href="' . \Initiator::e(self::url($filters + ['format' => 'csv'])) . '">'
            . \Initiator::e(_('Export CSV')) . '</a></p>';
        $this->reportTable($requested > $pages ? $lastPage : $hosts, $count, min($requested, $pages), $pages, $filters);
    }

    /**
     * The native report data/export entry points use the same filtered rows
     * and cell formatting as the report view.
     */
    protected function reportRows()
    {
        Authorization::assertPermission('host.view');
        $rows = [];
        foreach (HardwareCompliance::report(self::filters()) as $host) {
            foreach (self::lines($host) as $line) {
                $rows[] = $line;
            }
        }
        return [
            'data' => $rows,
            'recordsTotal' => count($rows),
            'recordsFiltered' => count($rows),
            'truncated' => false
        ];
    }

    public function exportAll()
    {
        try {
            Authorization::assertPermission('host.view');
            $this->writeCsv(self::filters());
        } catch (\Exception $error) {
            throw self::pageError($error);
        }
    }

    public function filePost(): void
    {
        self::requirePostMethod();
        self::checkAuthAndCSRF();
        Authorization::assertPermission('host.view');
        try {
            $this->applyChange();
        } catch (\Exception $error) {
            throw self::pageError($error);
        }
    }

    private function applyChange(): void
    {
        $action = self::input(INPUT_POST, 'action');
        $id = self::integer(INPUT_POST, 'profile');
        if ('save' === $action) {
            $alternatives = filter_input(INPUT_POST, 'alternatives', FILTER_DEFAULT, FILTER_REQUIRE_ARRAY);
            $id = HardwareCompliance::save(
                $id,
                self::integer(INPUT_POST, 'revision'),
                self::input(INPUT_POST, 'name'),
                self::submittedRules(is_array($alternatives) ? $alternatives : [])
            );
        } elseif ('retire' === $action && 'yes' === self::input(INPUT_POST, 'confirm')) {
            HardwareCompliance::retire($id, self::integer(INPUT_POST, 'revision'));
            $id = 0;
        } elseif ('attach' === $action || 'detach' === $action) {
            HardwareCompliance::assign(
                $id,
                self::input(INPUT_POST, 'type'),
                self::integer(INPUT_POST, 'target'),
                'attach' === $action
            );
        } else {
            throw new \InvalidArgumentException(_('Invalid hardware compliance action.'), 400);
        }
        header('Location: ' . self::url(['view' => 'profiles', 'profile' => $id]), true, 303);
        exit;
    }

    private static function pageError(\Exception $error): \Exception
    {
        if ($error instanceof \InvalidArgumentException && 0 === $error->getCode()) {
            $error = new \InvalidArgumentException($error->getMessage(), 400, $error);
        }
        $status = (int)$error->getCode();
        if (!$error instanceof \PDOException && $status >= 400 && $status < 500) {
            return RouteProblem::caught($error);
        }
        return $error;
    }

    private static function input(int $from, string $key): string
    {
        $value = filter_input($from, $key);
        return is_string($value) ? trim($value) : '';
    }

    private static function integer(int $from, string $key, int $default = 0, int $max = 2147483647): int
    {
        $value = filter_input($from, $key, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $max]]);
        return is_int($value) ? $value : $default;
    }

    private static function filters(): array
    {
        $filters = [
            'group' => self::integer(INPUT_GET, 'group'),
            'model' => self::integer(INPUT_GET, 'model'),
            'profile' => self::integer(INPUT_GET, 'profile'),
            'age' => self::integer(INPUT_GET, 'age', HardwareComplianceRules::DEFAULT_MAX_AGE, 3650),
            'host' => mb_substr(self::input(INPUT_GET, 'host'), 0, 100),
            'state' => self::input(INPUT_GET, 'state'),
            'metric' => self::input(INPUT_GET, 'metric'),
            'reason' => self::input(INPUT_GET, 'reason')
        ];
        foreach (['group', 'model', 'profile'] as $key) {
            $raw = self::input(INPUT_GET, $key);
            if (!$filters[$key] && '' !== $raw && '0' !== $raw) {
                throw new \InvalidArgumentException(_('Invalid hardware compliance target.'), 400);
            }
        }
        foreach ([
            'state' => HardwareComplianceRules::STATES,
            'metric' => array_keys(HardwareComplianceRules::labels()),
            'reason' => array_keys(HardwareCompliance::reasons())
        ] as $key => $supported) {
            if ('' !== $filters[$key] && !in_array($filters[$key], $supported, true)) {
                throw new \InvalidArgumentException(_('Invalid hardware compliance filter.'), 400);
            }
        }
        return $filters;
    }

    private static function select(string $name, string $label, array $choices, string $selected = '', string $empty = ''): void
    {
        echo '<label class="form-label">' . \Initiator::e($label)
            . '<select class="form-select" name="' . \Initiator::e($name) . '">';
        if ('' !== $empty) {
            echo '<option value="">' . \Initiator::e($empty) . '</option>';
        }
        foreach ($choices as $key => $text) {
            printf(
                '<option value="%s"%s>%s</option>',
                \Initiator::e((string)$key),
                (string)$key === $selected ? ' selected' : '',
                \Initiator::e((string)$text)
            );
        }
        echo '</select></label>';
    }

    private static function inputField(string $name, string $label, string $value, string $type = 'text'): void
    {
        printf(
            '<label class="form-label">%s<input class="form-control" type="%s" name="%s" value="%s"%s></label>',
            \Initiator::e($label),
            $type,
            \Initiator::e($name),
            self::_exactValue($value),
            'number' === $type ? ' min="1" max="3650"' : ''
        );
    }

    private static function hidden(array $values): void
    {
        foreach ($values as $key => $value) {
            printf('<input type="hidden" name="%s" value="%s">', \Initiator::e((string)$key), \Initiator::e((string)$value));
        }
    }

    private static function submit(string $label): void
    {
        echo '<button class="btn btn-primary" type="submit">' . \Initiator::e($label) . '</button>';
    }

    private static function getForm(array $values = []): void
    {
        echo '<form method="get" class="d-flex flex-wrap gap-2 align-items-center mb-3">';
        self::hidden(['node' => 'report', 'sub' => 'file', 'f' => base64_encode('hardware compliance')] + $values);
    }

    private function filterForm(array $filters): void
    {
        self::getForm();
        self::inputField('host', _('Host name'), $filters['host']);
        self::select('group', _('Group'), array_column(HardwareCompliance::targets('group'), 'name', 'id'), (string)$filters['group'], _('All'));
        self::select('model', _('Hardware Model'), array_column(HardwareCompliance::targets('hardwaremodel'), 'name', 'id'), (string)$filters['model'], _('All'));
        self::select('profile', _('Profile'), array_column(HardwareCompliance::profiles(), 'name', 'id'), (string)$filters['profile'], _('All'));
        $states = [];
        foreach (HardwareComplianceRules::STATES as $state) {
            $states[$state] = self::state($state);
        }
        self::select('state', _('Result'), $states, $filters['state'], _('All'));
        self::select('metric', _('Measurement'), HardwareComplianceRules::labels(), $filters['metric'], _('All'));
        self::select('reason', _('Reason'), HardwareCompliance::reasons(), $filters['reason'], _('All'));
        self::inputField('age', _('Maximum observation age (days)'), (string)$filters['age'], 'number');
        self::submit(_('Apply filters'));
        echo '</form>';
    }

    private static function state(string $state): string
    {
        $labels = [
            'Compliant' => _('Compliant'),
            'Non-compliant' => _('Non-compliant'),
            'Unknown' => _('Unknown'),
            'Not applicable' => _('Not applicable')
        ];
        return $labels[$state] ?? '';
    }

    private static function operationLabels(): array
    {
        return ['eq' => _('Exactly'), 'in' => _('One of'), 'min' => _('At least'), 'max' => _('At most')];
    }

    private static function heads(): array
    {
        return [_('Host'), _('Result'), _('Profile and assignment'), _('Alternative'), _('Measurement'),
            _('Expected'), _('Observed'), _('Observation time'), _('Rule result'), _('Reason')];
    }

    private static function lines(array $host): array
    {
        $lines = [];
        $metrics = HardwareComplianceRules::labels();
        $ops = self::operationLabels();
        foreach ($host['rows'] as $row) {
            $lines[] = [
                $host['host'], self::state($host['state']),
                $row['profile'] . ' / ' . $row['revision'] . ' (' . implode(', ', array_unique($row['origins'])) . ')',
                $row['alternative'], $metrics[$row['metric']], $ops[$row['op']] . ' ' . implode(' / ', $row['values']),
                (string)$row['observed'], $row['time'], self::state($row['state']), HardwareCompliance::reason($row['reason'])
            ];
        }
        if (!$lines) {
            $lines[] = [$host['host'], self::state($host['state']), implode(', ', $host['profiles']),
                '', '', '', '', '', '', HardwareCompliance::reason($host['reason'])];
        }
        return $lines;
    }

    private function reportTable(array $hosts, int $count, int $page, int $pages, array $filters): void
    {
        echo '<div class="table-responsive"><table class="table table-striped"><thead><tr>';
        foreach (self::heads() as $head) {
            echo '<th scope="col">' . \Initiator::e($head) . '</th>';
        }
        echo '</tr></thead><tbody>';
        foreach ($hosts as $host) {
            foreach (self::lines($host) as $line) {
                echo '<tr>';
                foreach ($line as $cell) {
                    echo '<td>' . \Initiator::e($cell) . '</td>';
                }
                echo '</tr>';
            }
        }
        echo '</tbody></table></div>';
        echo '<p>' . \Initiator::e(sprintf(_('%1$d hosts. Page %2$d of %3$d.'), $count, $page, $pages)) . '</p>';
        foreach ([[$page - 1, _('Previous')], [$page + 1, _('Next')]] as [$number, $label]) {
            if ($number > 0 && $number <= $pages) {
                echo '<a class="btn btn-secondary me-2" href="' . \Initiator::e(self::url($filters + ['page' => $number]))
                    . '">' . \Initiator::e($label) . '</a>';
            }
        }
    }

    private function writeCsv(array $filters): void
    {
        $stream = fopen('php://temp', 'w+b');
        if (false === $stream) {
            throw new \RuntimeException(_('The CSV export could not be opened.'), 500);
        }
        try {
            if (false === fwrite($stream, "\xEF\xBB\xBF") || false === fputcsv($stream, self::heads(), ',', '"', '')) {
                throw new \RuntimeException(_('The CSV export could not be written.'), 500);
            }
            HardwareCompliance::eachReportedHost($filters, static function (array $host) use ($stream): void {
                foreach (self::lines($host) as $line) {
                    if (false === fputcsv($stream, array_map([self::class, 'csvFormulaSafe'], $line), ',', '"', '')) {
                        throw new \RuntimeException(_('The CSV export could not be written.'), 500);
                    }
                }
            });
            rewind($stream);
            $this->sendCsv($stream);
        } finally {
            fclose($stream);
        }
        exit;
    }

    /** @param resource $stream */
    private function sendCsv($stream): void
    {
        while (ob_get_level()) {
            ob_end_clean();
        }
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="hardware-compliance.csv"');
        header('Cache-Control: private, no-store');
        fpassthru($stream);
    }

    private function profiles(array $filters): void
    {
        $profiles = array_column(HardwareCompliance::profiles(), null, 'id');
        $id = $filters['profile'];
        if ($id && !isset($profiles[$id])) {
            throw new \RuntimeException(_('A referenced object does not exist.'), 404);
        }
        echo '<h2>' . \Initiator::e(_('Hardware compliance profiles')) . '</h2>';
        echo '<p><a href="' . \Initiator::e(self::url(['group' => $filters['group'], 'age' => $filters['age']])) . '">'
            . \Initiator::e(_('Hardware Compliance')) . '</a></p>';
        self::getForm(['view' => 'profiles', 'group' => $filters['group'], 'age' => $filters['age']]);
        self::select('profile', _('Profile'), array_column($profiles, 'name', 'id'), (string)$id, _('Select a profile'));
        self::submit(_('Open'));
        echo '</form>';
        if ($id) {
            $this->assignments($id);
        }
        if (!HardwareCompliance::canEdit()) {
            if ($id) {
                $this->readRules($profiles[$id]);
            }
            return;
        }
        if ($id) {
            echo '<p><a href="' . \Initiator::e(self::url(['view' => 'profiles', 'group' => $filters['group'], 'age' => $filters['age']]))
                . '">' . \Initiator::e(_('New profile')) . '</a></p>';
        }
        $reference = self::integer(INPUT_GET, 'reference');
        if (!$id) {
            $this->referencePicker($filters);
        }
        $profile = $profiles[$id] ?? ['name' => '', 'revision' => 0];
        $alternatives = $id ? HardwareCompliance::profileRules($profile) : [['name' => _('Standard'), 'rules' => []]];
        if (!$id && $reference) {
            $alternatives[0]['rules'] = HardwareCompliance::reference($filters['group'], $reference, $filters['age']);
            echo '<p>' . \Initiator::e(
                $alternatives[0]['rules'] ? _('Review and edit the suggested rules before publishing.') : _('This host has no suitable current observations.')
            ) . '</p>';
        }
        (new Page())->addJavascript('js/fog/report/fog.hardware.compliance.js');
        $this->editor($id, $profile, $alternatives);
        if ($id) {
            self::postForm(['action' => 'retire', 'profile' => $id, 'revision' => $profile['revision']]);
            echo '<label class="form-check-label"><input class="form-check-input" type="checkbox" name="confirm" value="yes" required> '
                . \Initiator::e(_('Remove this profile and its assignments. Published revisions remain in the database.')) . '</label> ';
            self::submit(_('Remove profile'));
            echo '</form>';
        }
    }

    private function readRules(array $profile): void
    {
        $metrics = HardwareComplianceRules::labels();
        $ops = self::operationLabels();
        foreach (HardwareCompliance::profileRules($profile) as $alternative) {
            echo '<h3>' . \Initiator::e($alternative['name']) . '</h3><ul>';
            foreach ($alternative['rules'] as $rule) {
                echo '<li>' . \Initiator::e($metrics[$rule['metric']] . ' / ' . $ops[$rule['op']]
                    . ' ' . implode(' / ', $rule['values'])) . '</li>';
            }
            echo '</ul>';
        }
    }

    private function assignments(int $profile): void
    {
        echo '<h3>' . \Initiator::e(_('Assignments')) . '</h3>';
        foreach (HardwareCompliance::attachments($profile) as $target) {
            echo '<div class="d-flex flex-wrap gap-2 align-items-center mb-2">'
                . \Initiator::e($target['name']);
            $type = (string)$target['type'];
            if (Authorization::can($type . '.edit') && ('group' === $type || HardwareCompliance::canEdit())) {
                self::postForm(['action' => 'detach', 'profile' => $profile, 'type' => $type, 'target' => $target['id']]);
                self::submit(_('Detach'));
                echo '</form>';
            }
            echo '</div>';
        }
        foreach (['group' => _('Group'), 'hardwaremodel' => _('Hardware Model')] as $type => $label) {
            if (!Authorization::can($type . '.edit') || ('group' !== $type && !HardwareCompliance::canEdit())) {
                continue;
            }
            self::postForm(['action' => 'attach', 'profile' => $profile, 'type' => $type]);
            self::select('target', $label, array_column(HardwareCompliance::targets($type), 'name', 'id'), '', _('Select a target'));
            self::submit(_('Attach'));
            echo '</form>';
        }
    }

    private function referencePicker(array $filters): void
    {
        if (!Authorization::can('group.view')) {
            return;
        }
        echo '<h3>' . \Initiator::e(_('Start from a reference computer')) . '</h3>';
        self::getForm(['view' => 'profiles', 'age' => $filters['age']]);
        self::select('group', _('Reference group'), array_column(HardwareCompliance::targets('group'), 'name', 'id'), (string)$filters['group'], _('Select a group'));
        self::submit(_('Show computers'));
        echo '</form>';
        if ($filters['group']) {
            self::getForm(['view' => 'profiles', 'group' => $filters['group'], 'age' => $filters['age']]);
            self::select('reference', _('Reference computer'), array_column(HardwareCompliance::referenceHosts($filters['group']), 'hostName', 'hostID'), (string)self::integer(INPUT_GET, 'reference'), _('Select a computer'));
            self::submit(_('Suggest rules'));
            echo '</form>';
        }
    }

    private static function postForm(array $values, string $attributes = ''): void
    {
        echo '<form method="post" class="mb-2" action="' . \Initiator::e(self::url()) . '"' . $attributes . '>';
        self::hidden(['_csrf' => CSRF::token()] + $values);
    }

    private function editor(int $id, array $profile, array $alternatives): void
    {
        echo '<h3>' . \Initiator::e($id ? _('Edit profile') : _('New profile')) . '</h3>';
        echo '<p>' . \Initiator::e(_('All rules in an alternative must pass. Enter one allowed value per line for One of. FOS usable RAM excludes reserved memory.')) . '</p>';
        self::postForm(['action' => 'save', 'profile' => $id, 'revision' => $profile['revision']], ' data-compliance-editor');
        self::inputField('name', _('Profile name'), (string)$profile['name']);
        echo '<div data-alternatives>';
        foreach ($alternatives as $index => $alternative) {
            $this->alternative((string)$index, $alternative);
        }
        echo '</div><button type="button" class="btn btn-secondary my-2" data-add-alternative>'
            . \Initiator::e(_('Add alternative')) . '</button> ';
        self::submit(_('Publish revision'));
        echo '<template data-alternative-template>';
        $this->alternative('ALT', ['name' => '', 'rules' => []]);
        echo '</template><template data-rule-template>';
        $this->rule('ALT', 'RULE', ['metric' => 'manufacturer', 'op' => 'eq', 'values' => []]);
        echo '</template></form>';
    }

    private function alternative(string $index, array $alternative): void
    {
        echo '<fieldset class="border rounded p-2 mb-2" data-alternative="' . $index . '"><legend>'
            . \Initiator::e(_('Allowed configuration')) . '</legend>';
        self::inputField("alternatives[$index][name]", _('Alternative name'), $alternative['name']);
        echo '<div data-rules>';
        $rules = $alternative['rules'] ?: [['metric' => 'manufacturer', 'op' => 'eq', 'values' => []]];
        foreach ($rules as $position => $rule) {
            $this->rule($index, (string)$position, $rule);
        }
        echo '</div><button type="button" class="btn btn-secondary" data-add-rule>' . \Initiator::e(_('Add rule'))
            . '</button> <button type="button" class="btn btn-secondary" data-remove-alternative>'
            . \Initiator::e(_('Remove alternative')) . '</button></fieldset>';
    }

    private function rule(string $alternative, string $index, array $rule): void
    {
        $key = "alternatives[$alternative][rules][$index]";
        echo '<div class="d-flex flex-wrap gap-2 align-items-center mb-2" data-rule>';
        self::select($key . '[metric]', _('Measurement'), HardwareComplianceRules::labels(), $rule['metric']);
        self::select($key . '[op]', _('Operator'), self::operationLabels(), $rule['op']);
        echo '<label class="form-label">' . \Initiator::e(_('Expected value'))
            . '<textarea class="form-control" rows="2" name="' . $key . '[values]">'
            . self::_exactValue(implode("\n", $rule['values'])) . '</textarea></label>'
            . '<button type="button" class="btn btn-secondary" data-remove-rule>' . \Initiator::e(_('Remove rule'))
            . '</button></div>';
    }

    /**
     * Translate the editable form into the typed rule document.
     */
    private static function submittedRules(array $submitted): array
    {
        $result = [];
        foreach ($submitted as $alternative) {
            if (!is_array($alternative) || !is_array($alternative['rules'] ?? null)) {
                throw new \InvalidArgumentException(_('An alternative needs rules.'), 400);
            }
            $rules = [];
            foreach ($alternative['rules'] as $rule) {
                if (!is_array($rule) || !is_string($rule['values'] ?? null) || strlen($rule['values']) > 32032) {
                    throw new \InvalidArgumentException(_('A rule value is invalid.'), 400);
                }
                $values = preg_split('/\R/u', trim($rule['values']));
                $rules[] = [
                    'metric' => $rule['metric'] ?? null,
                    'op' => $rule['op'] ?? null,
                    'values' => $values
                ];
            }
            $result[] = ['name' => $alternative['name'] ?? null, 'rules' => $rules];
        }
        return $result;
    }
}
