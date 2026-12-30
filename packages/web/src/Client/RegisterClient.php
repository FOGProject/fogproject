<?php
/**
 * Registers mac's to the host.
 * If using the new client can also register new hosts
 * into a pending status.
 *
 * PHP version 7.4+
 *
 * @category RegisterClient
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Client;

use FOG\Audit\Audit;
use FOG\Exception\DuplicateKey;
use FOG\Items\Host;
use FOG\Router\Route;

/**
 * Registers mac's to the host.
 * If using the new client can also register new hosts
 * into a pending status.
 *
 * @category RegisterClient
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class RegisterClient extends FOGClient
{
    /**
     * Module associated shortname
     *
     * @var string
     */
    public $shortName = 'hostregister';

    /**
     * Function returns data that will be translated to json
     *
     * @return array
     * @throws Exception
     */
    public function json()
    {
        $MACs = self::getHostItem(
            true,
            false,
            false,
            true
        );
        $keys = [
            'FOG_ENFORCE_HOST_CHANGES',
            'FOG_QUICKREG_MAX_PENDING_MACS'
        ];
        list(
            $enforce,
            $maxPending
        ) = self::getSetting($keys);
        $hostname = filter_input(INPUT_POST, 'hostname');
        if (!$hostname) {
            $hostname = filter_input(INPUT_GET, 'hostname');
        }
        if (!self::$Host->isValid()) {
            self::$Host = (new Host(['name' => $hostname]))->load('name');
            // A host found by name, pending or approved, is not shown to be
            // this caller's: none of its MACs is a confirmed MAC of that
            // host, or the lookup above would have found it. Its MACs go
            // below as pending MACs for an administrator to approve. Only a
            // name no host holds is a new registration (#2928).
            if (!self::$Host->isValid()) {
                if (!(new Host())->isHostnameSafe($hostname)) {
                    if (!self::$json) {
                        echo '#!ih';
                        exit;
                    }
                    return ['error' => 'ih'];
                }
                $PriMAC = array_shift($MACs);
                // The header goes in before the create, as FOS registration
                // does, so the create's change rows attach to it. Only
                // a write is recorded: a request that changes nothing (ig,
                // over the pending limit) comes back every check-in (#2954).
                Audit::record([
                    'type' => 'host.register',
                    'authSource' => Audit::SOURCE_ANONYMOUS,
                    'subjectType' => 'host',
                    'renderable' => 1
                ]);
                self::$Host = (new Host())
                    ->set('name', $hostname)
                    ->set(
                        'description',
                        _('Pending Registration created by FOG_CLIENT')
                    )
                    // A pending registration names no image. NULL rather
                    // than 0 since schema step 386 -- see that step.
                    ->set('imageID', null)
                    ->set('pending', "1")
                    ->set('enforce', (string)$enforce)
                    ->addPriMAC($PriMAC)
                    ->plainInsert();
                try {
                    $hostSaved = self::$Host->save();
                } catch (DuplicateKey $e) {
                    // A host took the name between the lookup and the
                    // insert: the answer the client already gets for a
                    // failed save. Host::save() also throws this for the
                    // primary MAC's row, so the reason names both.
                    Audit::markOutcome(Audit::FAILED, 'host name or MAC taken');
                    return ['error' => 'db'];
                } catch (\RuntimeException $e) {
                    // A temporary maintenance host reserved the primary MAC
                    // after the lookup (#3146). No host row is written, and
                    // the client gets the answer of a taken MAC.
                    if (409 !== $e->getCode()) {
                        throw $e;
                    }
                    Audit::markOutcome(Audit::FAILED, 'primary MAC in use');
                    return ['error' => 'db'];
                }
                // The result, not isValid(): a host whose primary MAC did not
                // store has an id but cannot be found by its MAC (#2968).
                if (!$hostSaved || !self::$Host->isValid()) {
                    Audit::markOutcome(Audit::FAILED, 'host save failed');
                    return ['error' => 'db'];
                }
                Audit::identify(
                    'host',
                    (int)self::$Host->get('id'),
                    (string)self::$Host->get('name')
                );
                // Only after the save: addMAC() writes the hostMAC rows at
                // once with the id the object holds, and before save() a new
                // host holds none, so insertBatch()'s foreign-key guard threw
                // and the whole registration died -- silently, because the
                // client protocol answers an uncaught error with an empty
                // 200. That made a multi-NIC machine unable to register at
                // all while a single-NIC one worked. The primary is
                // unaffected -- addPriMAC() stages it and save() writes it
                // once the id exists.
                // A MAC another host owns is dropped: addMAC() would move it.
                $owned = self::$Host->macsOwnedElsewhere($MACs ?: []);
                $MACs = array_filter(
                    (array)$MACs,
                    function ($mac) use ($owned) {
                        return !in_array(Host::macToLower($mac), $owned, true);
                    }
                );
                if (count($MACs ?: [])) {
                    try {
                        self::$Host->addUnreservedMacs($MACs);
                    } catch (\Exception $e) {
                        // The insert writes at once and throws on failure;
                        // the header must not stay "allowed" (#2954). The
                        // client's answer is unchanged.
                        Audit::markOutcome(Audit::FAILED, 'MAC insert failed');
                        throw $e;
                    }
                }
                return ['complete' => true];
            }
        }
        // Counted for the host the MACs go to, which can be the one found by
        // name; counted before the lookup, that host was never measured.
        $find = [
            'hostID' => self::$Host->get('id'),
            'pending' => [1]
        ];
        $pendingMACcount = count(Route::getIds('macaddressassociation', $find, 'mac') ?: []);
        $MACs = self::parseMacList(
            $MACs,
            false,
            true
        );
        $KnownMACs = self::$Host->getMyMacs(false);
        $MACs = array_unique(
            array_diff(
                $MACs,
                (array)$KnownMACs
            )
        );
        $lowerAndTrim = function ($element) {
            return strtolower(trim($element));
        };
        $MACs = array_map(
            $lowerAndTrim,
            $MACs
        );
        // Before the pending limit: a MAC another host owns is not ours to
        // count or to move. addPendMAC() would take it from its owner.
        $owned = self::$Host->macsOwnedElsewhere($MACs);
        $MACs = array_diff($MACs, $owned);
        if (count($MACs ?: [])) {
            // Checked against the batch, not just what is already stored:
            // the old `$pendingMACcount > $maxPending` let a host at the
            // limit add one more batch, so 0 never disabled anything.
            if (self::pendingLimitExceeded(
                $pendingMACcount,
                count($MACs),
                $maxPending
            )) {
                return [
                    // One msgid, so a translation can reorder the number.
                    'error' => sprintf(
                        _('Too many MACs. Only allowed to have %d additional macs.'),
                        $maxPending
                    )
                ];
            }
            // The host exists, so the header names it now (#2954). It is
            // recorded after the write, so it counts what was stored.
            $audit = [
                'type' => 'host.pendingmac',
                'authSource' => Audit::SOURCE_ANONYMOUS,
                'subjectType' => 'host',
                'subjectID' => self::$Host->get('id'),
                'subjectLabel' => self::$Host->get('name'),
                'renderable' => 1
            ];
            try {
                // insertBatch() writes the rows here, not at save().
                $MACs = self::$Host->addUnreservedMacs($MACs, true);
            } catch (\Exception $e) {
                // A failed row counts the MACs that were tried.
                Audit::record($audit + [
                    'affectedCount' => count($MACs),
                    'outcome' => Audit::FAILED,
                    'text' => 'pending MAC insert failed'
                ]);
                throw $e;
            }
            if (!$MACs) {
                // Every new MAC is reserved now: the answer for owned MACs.
                Audit::record($audit + [
                    'outcome' => Audit::FAILED,
                    'text' => 'every new MAC is in use'
                ]);
                return ['error' => 'ig'];
            }
            Audit::record($audit + ['affectedCount' => count($MACs)]);
            if (!self::$Host->save()) {
                Audit::markOutcome(Audit::FAILED, 'host save failed');
                return ['error' => 'db'];
            }
            return ['complete' => true];
        }
        return ['error' => 'ig'];
    }
    /**
     * Whether storing $new more pending MACs would take a host past
     * FOG_QUICKREG_MAX_PENDING_MACS. A max of 0 stores none, which is
     * how pending MACs are turned off.
     *
     * @param int   $pending pending MACs the host already has
     * @param int   $new     MACs this check-in would add
     * @param mixed $max     the setting's value
     *
     * @return bool
     */
    public static function pendingLimitExceeded($pending, $new, $max)
    {
        return ($pending + $new) > max(0, (int)$max);
    }
}
