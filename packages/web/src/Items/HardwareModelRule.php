<?php
/**
 * A hardware model rule (#2651).
 *
 * PHP version 7.4+
 *
 * @category HardwareModelRule
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\Items;

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Base\FOGController;
use FOG\Db\PDODB;
use FOG\Exception\DuplicateKey;
use FOG\Router\HTTPResponseCodes;
use FOG\Util\HardwareModelMatcher;

/**
 * A hardware model rule (ADR 0056 D3, D4): one to five conditions name one
 * model of one manufacturer, and all of them must match (#3828). A NULL
 * manufacturer is any manufacturer (#3584).
 *
 * A condition is one literal pattern on one SMBIOS source. The pattern is
 * stored normalized (HardwareModelMatcher::normalize()), the same form the
 * matcher compares. A wildcard mode needs at least four characters. The source
 * and the mode are plain strings, not enums.
 *
 * `source`, `mode` and `pattern` are the first condition. `conditions` has the
 * others as JSON text, NULL for none, and `conditionsKey` is its SHA-256 for
 * the unique key. save() sorts all of them, so the same conditions in another
 * order are the same rule.
 *
 * All rules are one list, across every model (#3829). FOG tries them from the
 * top and stops at the first match. `order` is the place in that list, 1 for
 * the top. Every write here numbers the whole list 1, 2, 3, in one
 * transaction that locks it. A rule that SQL inserted has no number: it stands
 * after every rule that has one.
 *
 * @category HardwareModelRule
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class HardwareModelRule extends FOGController
{
    /**
     * The ORDER BY of the list. Every reader that needs the order uses it.
     *
     * @var string
     */
    const LIST_ORDER = '`hwrOrder` IS NULL, `hwrOrder`, `hwrID`';
    /**
     * hwrConditions in a SELECT. A NULL with a hash is a list that got lost,
     * and not a rule with one condition. It reads as '', which is no list, so
     * the rule never matches.
     *
     * @var string
     */
    const CONDITIONS_COLUMN = "IF(`hwrConditions` IS NULL AND `hwrConditionsKey` <> '', '', `hwrConditions`) "
        . 'AS `hwrConditions`';
    /**
     * The rules table.
     *
     * @var string
     */
    protected $databaseTable = 'hardwareModelRules';
    /**
     * The table fields and common names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'hwrID',
        'modelID' => 'hwrModelID',
        'manufacturerID' => 'hwrManufacturerID',
        'source' => 'hwrSource',
        'mode' => 'hwrMode',
        'pattern' => 'hwrPattern',
        'order' => 'hwrOrder',
        'conditions' => 'hwrConditions',
        'conditionsKey' => 'hwrConditionsKey'
    ];
    /**
     * The required fields. The manufacturer is not here, because isValid()
     * reads this list and a stored rule may have none. save() and
     * RouteFieldPolicy::EXPLICIT_NONE make a create name it.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'modelID',
        'source',
        'mode',
        'pattern'
    ];
    /**
     * Stores the rule, with its conditions normalized and sorted.
     *
     * `conditions` takes a list of `source`, `mode` and `pattern`, and null or
     * [] for none. A rule whose stored list cannot be read is refused until a
     * caller sets a list, [] too. A null is not enough: that is what a client
     * reads for such a list. So a save never drops a condition that nobody
     * saw.
     *
     * A new rule goes to the end of the list. With an `order` it goes to that
     * place, and the rules from there on move down. An `order` past the end,
     * or none, is the end. A stored rule moves only when its `order` changed.
     *
     * @throws \InvalidArgumentException with code 400 for an unknown source
     *                                   or mode, an empty pattern, a
     *                                   wildcard pattern under four
     *                                   characters, too many conditions, the
     *                                   same one twice, a list that is no
     *                                   list of conditions, a manufacturer
     *                                   that is missing or is no id, or an
     *                                   order that is no place in the list
     * @throws DuplicateKey              for a second rule of the manufacturer,
     *                                   or of any, with these conditions
     * @throws \Exception                code 403 for a move that the caller
     *                                   may not make (_assertMayReorder()),
     *                                   and for a new rule before the end by
     *                                   a caller without hardwaremodel.edit
     *
     * @return bool|object
     */
    public function save()
    {
        if (!$this->wasFound()) {
            return $this->_saveSettled();
        }
        // What the caller set. A run again after a deadlock starts from it.
        $before = [$this->data, $this->dirty, $this->original];
        return self::$DB->retryTransaction(function () use ($before) {
            list($this->data, $this->dirty, $this->original) = $before;
            $this->_readStored();
            return $this->_saveSettled();
        });
    }
    /**
     * Reads the conditions that the row has now, and locks it.
     *
     * A save sorts all the conditions and writes them back. So it must sort the
     * ones that the row has now, and not the ones from the load, which can lack
     * a condition that another request added since then. A field that the caller
     * set stays: `pattern` alone is for the condition that is first now.
     *
     * @return void
     */
    private function _readStored()
    {
        if (isset($this->dirty['order'])) {
            // _saveInList() locks every rule. To lock this one first and the
            // others later can deadlock with a second writer.
            self::_lockList();
        }
        $rows = self::$DB->query(
            'SELECT `hwrSource` AS `source`, `hwrMode` AS `mode`, `hwrPattern` AS `pattern`, '
            . self::CONDITIONS_COLUMN . ', `hwrConditionsKey` AS `conditionsKey` '
            . 'FROM `hardwareModelRules` WHERE `hwrID` = ' . (int)$this->get('id') . ' FOR UPDATE'
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        foreach ((array)$rows as $row) {
            $row['conditions'] = $row['hwrConditions'];
            unset($row['hwrConditions']);
            foreach ($row as $field => $value) {
                $this->original[$field] = $value;
                if (!isset($this->dirty[$field])) {
                    $this->data[$field] = $value;
                }
            }
        }
    }
    /**
     * The checks and the write of save().
     *
     * @throws \InvalidArgumentException see save()
     * @throws DuplicateKey              see save()
     * @throws \Exception                see save()
     *
     * @return bool|object
     */
    private function _saveSettled()
    {
        $this->_settleConditions();
        $this->_settleManufacturer();
        // UNIQUE lets NULL repeat, so the key hwrRule does not stop a second
        // rule of any manufacturer. This gives the answer that key gives.
        if ('' === (string)$this->get('manufacturerID')
            && self::anyRuleExists(
                (string)$this->get('source'),
                (string)$this->get('mode'),
                (string)$this->get('pattern'),
                (string)$this->get('conditionsKey'),
                (int)$this->get('id')
            )
        ) {
            throw $this->_sameRule();
        }
        try {
            return $this->_saveInList();
        } catch (DuplicateKey $e) {
            // The table has one unique key. The parent names conditionsKey,
            // which no page and no client knows.
            throw $this->_sameRule();
        }
    }
    /**
     * The refusal of a second rule with the same conditions. It has its own
     * sentence, because the field names mean nothing on the page.
     *
     * @return DuplicateKey
     */
    private function _sameRule(): DuplicateKey
    {
        return new DuplicateKey(
            $this->databaseTable,
            'hwrRule',
            [
                'hwrManufacturerID', 'hwrSource', 'hwrMode', 'hwrPattern',
                'hwrConditionsKey'
            ],
            ['manufacturerID', 'source', 'mode', 'pattern', 'conditions'],
            '' === (string)$this->get('manufacturerID')
                ? _('This rule already exists for any manufacturer')
                : _('This rule already exists for this manufacturer')
        );
    }
    /**
     * Checks the conditions and puts them in the one form that FOG stores.
     *
     * @throws \InvalidArgumentException with code 400
     *
     * @return void
     */
    private function _settleConditions()
    {
        $value = $this->data['conditions'] ?? null;
        if ([] === $value) {
            $others = [];
        } elseif (null === $value) {
            $stored = HardwareModelMatcher::conditionList($this->original['conditions'] ?? null);
            $others = null === $stored ? null : [];
        } elseif (is_string($value) && hash('sha256', $value) !== $this->get('conditionsKey')) {
            // Text is the stored list only when the key is its hash. A client
            // sends a list, never text.
            $others = null;
        } else {
            $others = HardwareModelMatcher::conditionList($value);
        }
        if (null === $others) {
            throw new \InvalidArgumentException(
                _(
                    'The other conditions of the rule must be a list. Each one '
                    . 'has a source, a mode and a pattern, and nothing else.'
                ),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
        $all = self::_settled(
            array_merge(
                [[
                    'source' => (string)$this->get('source'),
                    'mode' => (string)$this->get('mode'),
                    'pattern' => (string)$this->get('pattern')
                ]],
                $others
            )
        );
        foreach (array_shift($all) as $field => $first) {
            $this->set($field, $first);
        }
        $text = $all ? (string)json_encode($all, JSON_UNESCAPED_SLASHES) : null;
        $this->set('conditions', $text);
        $this->set('conditionsKey', null === $text ? '' : hash('sha256', $text));
    }
    /**
     * Puts all the conditions of a rule in the one form that FOG stores:
     * normalized and sorted.
     *
     * @param array $conditions each source, mode and pattern, the first one
     *                          first
     *
     * @throws \InvalidArgumentException with code 400 when they are refused
     *
     * @return array
     */
    private static function _settled(array $conditions): array
    {
        // One too many is enough for the refusal, however long the list is.
        $conditions = array_slice($conditions, 0, HardwareModelMatcher::MAX_CONDITIONS + 1);
        foreach ($conditions as $i => $condition) {
            // Until it stays: "&amp;amp;" is another text after each round, and
            // the matcher normalizes the stored pattern once more. A round for
            // each "amp;" of a long text takes minutes, so a text with more
            // bytes than a pattern can have gets one round. It is refused below.
            $pattern = $condition['pattern'];
            do {
                $was = $pattern;
                $pattern = HardwareModelMatcher::normalize($was);
            } while ($was !== $pattern && strlen($pattern) <= 3 * HardwareModelMatcher::MAX_LENGTH);
            $conditions[$i]['pattern'] = $pattern;
        }
        $refusal = HardwareModelMatcher::conditionsRefusal($conditions);
        if (null !== $refusal) {
            throw new \InvalidArgumentException(
                $refusal,
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
        return HardwareModelMatcher::sortConditions($conditions);
    }
    /**
     * Writes the row, and moves it in the list when its `order` changed.
     *
     * @throws \InvalidArgumentException with code 400 (_wantedOrder())
     * @throws DuplicateKey              for a rule that exists
     * @throws \Exception                code 403, see save()
     *
     * @return bool|object
     */
    private function _saveInList()
    {
        if ($this->wasFound() && !isset($this->dirty['order'])) {
            return parent::save();
        }
        $order = self::_wantedOrder($this->data['order'] ?? null);
        if ($this->wasFound() && null !== $order
            && $order === (int)($this->original['order'] ?? 0)
        ) {
            return parent::save();
        }
        return self::$DB->retryTransaction(function () use ($order) {
            $list = self::_lockList();
            // 0 holds the place of a new rule, which has no id yet.
            $id = $this->wasFound() ? (int)$this->get('id') : 0;
            $ids = array_values(array_diff(array_keys($list), [$id]));
            $at = min($order ?? PHP_INT_MAX, count($ids) + 1);
            array_splice($ids, $at - 1, 0, [$id]);
            if ($id > 0) {
                self::_assertMayReorder($list, $ids);
            } elseif ($at <= count($list)) {
                // The rules from there on move down: a change of the order,
                // which a caller who may only create does not have.
                Authorization::assertActorPermission(
                    'hardwaremodel.edit',
                    _('A new rule goes to the end. To put it before other rules you need the permission to edit hardware models.')
                );
            }
            self::_number($list, $ids);
            $this->set('order', $at);
            // Last, so a run again after a deadlock never finds the id of a
            // row that was rolled back. The throw takes the numbers back.
            if (!parent::save()) {
                throw new \RuntimeException(_('The rule could not be saved.'));
            }
            return $this;
        });
    }
    /**
     * Reads the `order` that a write asks for.
     *
     * @param mixed $value the value as sent
     *
     * @throws \InvalidArgumentException with code 400
     *
     * @return int|null the place, or null for the end
     */
    private static function _wantedOrder($value): ?int
    {
        if (null === $value || '' === $value) {
            return null;
        }
        $order = is_bool($value) ? false : filter_var(
            $value,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );
        if (false === $order) {
            throw new \InvalidArgumentException(
                _('The order of a rule must be a whole number of 1 or more.'),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
        return $order;
    }
    /**
     * Saves the order of the whole list (#3829).
     *
     * @param array $ids the id of every rule, first to last
     *
     * @throws \InvalidArgumentException code 400 for a value that is no id or
     *                                   an id that is there twice, 409 when
     *                                   the ids are not the ids of the rules
     *                                   that exist now
     * @throws \Exception                code 403 (_assertMayReorder())
     *
     * @return void
     */
    public static function saveOrder(array $ids)
    {
        foreach ($ids as $i => $id) {
            $ids[$i] = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        }
        if (in_array(false, $ids, true) || count(array_unique($ids)) !== count($ids)) {
            throw new \InvalidArgumentException(
                _('The list must have the id of each rule once.'),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
        self::$DB->retryTransaction(static function () use ($ids) {
            $list = self::_lockList();
            $before = array_keys($list);
            if (count($ids) !== count($before) || array_diff($ids, $before)) {
                throw new \InvalidArgumentException(
                    _(
                        'Somebody added or removed a rule since you opened '
                        . 'this list. Nothing was saved. Reload the page and '
                        . 'set the order again.'
                    ),
                    HTTPResponseCodes::HTTP_CONFLICT
                );
            }
            self::_assertMayReorder($list, $ids);
            self::_number($list, $ids);
            $moved = count(array_diff_assoc($ids, $before));
            if ($moved > 0) {
                // The numbers are plain SQL, so save() records no change.
                Audit::recordAside(
                    [
                        'type' => 'hardwaremodelrule.order',
                        'subjectType' => 'hardwaremodelrule',
                        'subjectLabel' => 'rule order',
                        'permission' => 'hardwaremodel.edit',
                        'affectedCount' => $moved,
                        'renderable' => 1,
                        'text' => substr(
                            'rule order: ' . implode(', ', $ids),
                            0,
                            Audit::MAX_DETAIL
                        )
                    ]
                );
            }
        });
    }
    /**
     * Numbers the list again after rules went away or came back, so `order`
     * is the place that the pages show.
     *
     * Inside a transaction it runs after the COMMIT. The caller's write has
     * landed, so a failure is only logged: the order of the rules is right
     * without it, and the next write of a rule numbers them.
     *
     * @param array $last the ids of the rules that go to the end, in order
     *
     * @return void
     */
    public static function settleOrder(array $last = [])
    {
        $settle = static function () use ($last) {
            self::$DB->retryTransaction(static function () use ($last) {
                $list = self::_lockList();
                $ids = array_keys($list);
                $last = array_intersect($last, $ids);
                self::_number($list, array_merge(array_diff($ids, $last), $last));
            });
        };
        if (PDODB::afterCommit($settle)) {
            return;
        }
        try {
            $settle();
        } catch (\Throwable $e) {
            self::error('The hardware model rules were not numbered: ' . $e->getMessage());
        }
    }
    /**
     * Reads the list and locks it, in a transaction. A second writer waits
     * here until the first one commits.
     *
     * @return array id => ['model' => int, 'order' => int|null], in list order
     */
    private static function _lockList(): array
    {
        $rows = self::$DB->query(
            'SELECT `hwrID`, `hwrModelID`, `hwrOrder` FROM `hardwareModelRules` '
            . 'ORDER BY ' . self::LIST_ORDER . ' FOR UPDATE'
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        $list = [];
        foreach ((array)$rows as $row) {
            $list[(int)$row['hwrID']] = [
                'model' => (int)$row['hwrModelID'],
                'order' => null === $row['hwrOrder'] ? null : (int)$row['hwrOrder']
            ];
        }
        return $list;
    }
    /**
     * Gives the rules the numbers 1, 2, 3, in one statement.
     *
     * @param array $list _lockList()
     * @param int[] $ids  every id of the list, first to last. A 0 keeps a
     *                    number free for a new rule.
     *
     * @return void
     */
    private static function _number(array $list, array $ids)
    {
        $ids = array_values($ids);
        $moved = array_filter(
            $ids,
            static function ($id, $i) use ($list) {
                return $id > 0 && $i + 1 !== $list[$id]['order'];
            },
            ARRAY_FILTER_USE_BOTH
        );
        if (!$moved) {
            return;
        }
        // Integers from _lockList(), so they go into the statement as they
        // are. FIELD() is the place of the id in the list, 1 for the first.
        self::$DB->query(
            'UPDATE `hardwareModelRules` SET `hwrOrder` = FIELD(`hwrID`, '
            . implode(', ', $ids) . ') WHERE `hwrID` IN (' . implode(', ', $moved) . ')'
        );
    }
    /**
     * Refuses a new order that the caller may not make.
     *
     * A rule that now stands before a rule of another model can match machines
     * that the other rule matched. So its model must pass the check that a
     * create and an edit of a rule have (assertWritable()).
     *
     * @param array $list _lockList(), in the order before the change
     * @param int[] $ids  the ids of the list, in the new order
     *
     * @throws \Exception code 403
     *
     * @return void
     */
    private static function _assertMayReorder(array $list, array $ids)
    {
        $was = array_flip(array_keys($list));
        $gain = [];
        // Of the rules below the one in hand, by model: the first old place.
        $below = [];
        foreach (array_reverse($ids) as $id) {
            $model = $list[$id]['model'];
            foreach ($below as $other => $place) {
                if ($other !== $model && $place < $was[$id]) {
                    $gain[$model] = $model;
                    break;
                }
            }
            $below[$model] = min($below[$model] ?? PHP_INT_MAX, $was[$id]);
        }
        HardwareModelImageAssociation::assertMatchWidenable($gain);
    }
    /**
     * Turns 0 into NULL (any manufacturer) and refuses a value that is no id.
     *
     * Any manufacturer must be asked for: 0 or null. A missing or an empty
     * value is refused, and so is a value the save would otherwise store as
     * NULL because it is no id. A stored rule whose manufacturer nobody set
     * keeps it.
     *
     * @throws \InvalidArgumentException with code 400
     *
     * @return void
     */
    private function _settleManufacturer()
    {
        if ($this->wasFound() && !isset($this->dirty['manufacturerID'])) {
            return;
        }
        $value = array_key_exists('manufacturerID', $this->data)
            ? $this->data['manufacturerID']
            : '';
        if (null === $value || 0 === $value || '0' === $value) {
            $this->set('manufacturerID', null);
            return;
        }
        if (is_bool($value)
            || false === filter_var(
                $value,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]
            )
        ) {
            throw new \InvalidArgumentException(
                _('Choose a manufacturer, or 0 for any manufacturer.'),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
    }
    /**
     * Whether another rule of any manufacturer has these conditions.
     *
     * @param string $source        the source of the first condition
     * @param string $mode          its mode
     * @param string $pattern       its normalized pattern
     * @param string $conditionsKey the hash of the others, '' for none
     * @param int    $notID         the rule being saved, 0 for a new one
     *
     * @return bool
     */
    public static function anyRuleExists(
        string $source,
        string $mode,
        string $pattern,
        string $conditionsKey,
        int $notID = 0
    ): bool {
        $q = self::$DB->link()->prepare(
            'SELECT COUNT(*) FROM `hardwareModelRules` '
            . 'WHERE `hwrManufacturerID` IS NULL AND `hwrSource` = ? '
            . 'AND `hwrMode` = ? AND `hwrPattern` = ? '
            . 'AND `hwrConditionsKey` = ? AND `hwrID` <> ?'
        );
        $q->execute([$source, $mode, $pattern, $conditionsKey, $notID]);
        $found = (int)$q->fetchColumn() > 0;
        $q->closeCursor();
        return $found;
    }
    /**
     * The labels of the sources and the modes, one map for the forms and the
     * grids.
     *
     * @return array source and mode, each value => label
     */
    public static function words(): array
    {
        return [
            'source' => [
                'sysproduct' => _('System product'),
                'sysversion' => _('System version'),
                'mbproductname' => _('Board product name'),
                'sysserial' => _('Serial number'),
                'caseasset' => _('Asset tag')
            ],
            'mode' => [
                'exact' => _('Equals'),
                'prefix' => _('Starts with'),
                'suffix' => _('Ends with'),
                'contains' => _('Contains')
            ]
        ];
    }
    /**
     * The answer of the API for `conditions`.
     *
     * @param string|null $stored hwrConditions
     *
     * @return array|null the conditions after the first, or null for none and
     *                    for a list that cannot be read. A client that sends
     *                    the null back changes nothing.
     */
    public static function otherConditions($stored): ?array
    {
        return HardwareModelMatcher::conditionList($stored) ?: null;
    }
    /**
     * What a grid and its edit dialog show for the conditions of one rule.
     *
     * A stored list that cannot be read is named in the text. In the dialog an
     * empty condition stands for it, so a save is refused until the user fills
     * it or removes it.
     *
     * @param array $row hwrSource, hwrMode, hwrPattern and hwrConditions
     *                   (CONDITIONS_COLUMN)
     *
     * @return array conditions: all of them, each source, mode and pattern.
     *               text: the same for a person, joined by AND.
     */
    public static function shown(array $row): array
    {
        $words = self::words();
        $others = HardwareModelMatcher::conditionList($row['hwrConditions']);
        $all = array_merge(
            [[
                'source' => (string)$row['hwrSource'],
                'mode' => (string)$row['hwrMode'],
                'pattern' => (string)$row['hwrPattern']
            ]],
            (array)$others
        );
        $text = '';
        foreach ($all as $i => $condition) {
            $one = sprintf(
                /* translators: %1$s is a source such as "Asset tag", %2$s a mode such as "Starts with", %3$s the text to find */
                _('%1$s: %2$s "%3$s"'),
                $words['source'][$condition['source']] ?? $condition['source'],
                $words['mode'][$condition['mode']] ?? $condition['mode'],
                $condition['pattern']
            );
            /* translators: two conditions of a rule, and both must match, such as: Asset tag: Starts with "SALE" */
            $text = 0 === $i ? $one : sprintf(_('%1$s AND %2$s'), $text, $one);
        }
        if (null === $others) {
            $text = sprintf(
                /* translators: %s is a condition such as: Asset tag: Starts with "SALE" */
                _('%s AND conditions that FOG cannot read, so this rule matches no computer'),
                $text
            );
            $all[] = ['source' => HardwareModelMatcher::SOURCES[0], 'mode' => 'exact', 'pattern' => ''];
        }
        return ['conditions' => $all, 'text' => $text];
    }
    /**
     * Refuses a create or edit of a rule that the caller may not make, because
     * its model holds images or bundles (#3584). The model is the one the
     * rule names after the write. Every page and REST write calls this.
     *
     * @param mixed $modelID        the model id as sent
     * @param mixed $manufacturerID the manufacturer id as sent
     *
     * @throws \Exception code 400 for an id that is not a whole number, 403
     *                    for a caller who may not
     *
     * @return void
     */
    public static function assertWritable($modelID, $manufacturerID)
    {
        // Whole numbers, so the model checked is the model stored.
        HardwareModelImageAssociation::assertWholeIds([$modelID, $manufacturerID]);
        HardwareModelImageAssociation::assertMatchWidenable([$modelID]);
    }
}
