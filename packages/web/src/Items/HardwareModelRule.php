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
 * A hardware model rule (ADR 0056 D3, D4): one literal pattern on one SMBIOS
 * source of one manufacturer names one model. A NULL manufacturer is any
 * manufacturer (#3584).
 *
 * The pattern is stored normalized (HardwareModelMatcher::normalize()), the
 * same form the matcher compares. A wildcard mode needs at least four
 * characters. The source and the mode are plain strings, not enums.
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
        'order' => 'hwrOrder'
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
     * Stores the rule, with the pattern normalized.
     *
     * A new rule goes to the end of the list. With an `order` it goes to that
     * place, and the rules from there on move down. An `order` past the end,
     * or none, is the end. A stored rule moves only when its `order` changed.
     *
     * @throws \InvalidArgumentException with code 400 for an unknown source
     *                                   or mode, an empty pattern, a
     *                                   wildcard pattern under four
     *                                   characters, a manufacturer that is
     *                                   missing or is no id, or an order that
     *                                   is no place in the list
     * @throws DuplicateKey              for a second rule of any manufacturer
     *                                   with this source, mode and pattern
     * @throws \Exception                code 403 for a move that the caller
     *                                   may not make (_assertMayReorder()),
     *                                   and for a new rule before the end by
     *                                   a caller without hardwaremodel.edit
     *
     * @return bool|object
     */
    public function save()
    {
        $pattern = HardwareModelMatcher::normalize((string)$this->get('pattern'));
        $refusal = HardwareModelMatcher::ruleRefusal(
            (string)$this->get('source'),
            (string)$this->get('mode'),
            $pattern
        );
        if (null !== $refusal) {
            throw new \InvalidArgumentException(
                $refusal,
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
        $this->set('pattern', $pattern);
        $this->_settleManufacturer();
        // UNIQUE lets NULL repeat, so the key hwrRule does not stop a second
        // rule of any manufacturer. This gives the answer that key gives.
        if ('' === (string)$this->get('manufacturerID')
            && self::anyRuleExists(
                (string)$this->get('source'),
                (string)$this->get('mode'),
                $pattern,
                (int)$this->get('id')
            )
        ) {
            throw new DuplicateKey(
                $this->databaseTable,
                'hwrRule',
                ['hwrManufacturerID', 'hwrSource', 'hwrMode', 'hwrPattern'],
                ['manufacturerID', 'source', 'mode', 'pattern']
            );
        }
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
     * Whether another rule of any manufacturer has this source, mode and
     * pattern.
     *
     * @param string $source  the source
     * @param string $mode    the mode
     * @param string $pattern the normalized pattern
     * @param int    $notID   the rule being saved, 0 for a new one
     *
     * @return bool
     */
    public static function anyRuleExists(
        string $source,
        string $mode,
        string $pattern,
        int $notID = 0
    ): bool {
        $q = self::$DB->link()->prepare(
            'SELECT COUNT(*) FROM `hardwareModelRules` '
            . 'WHERE `hwrManufacturerID` IS NULL AND `hwrSource` = ? '
            . 'AND `hwrMode` = ? AND `hwrPattern` = ? AND `hwrID` <> ?'
        );
        $q->execute([$source, $mode, $pattern, $notID]);
        $found = (int)$q->fetchColumn() > 0;
        $q->closeCursor();
        return $found;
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
