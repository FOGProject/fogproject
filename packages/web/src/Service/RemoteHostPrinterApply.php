<?php

namespace FOG\Service;

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Auth\SiteScope;
use FOG\Base\FOGBase;
use FOG\Db\DatabaseManager;
use FOG\Db\PDODB;
use FOG\Items\Host;
use FOG\Items\Printer;
use FOG\Router\ETag;

/** Preview and add direct printer assignments through confirmed peer mappings. */
final class RemoteHostPrinterApply extends FOGBase
{
    public static function supported(): bool
    {
        return in_array('paremoteapplied', DatabaseManager::tableColumns('printerAssoc'), true);
    }

    public static function authorize(): void
    {
        RemotePrinterCatalog::mainServer();
        foreach (['remoteserver.edit', 'host.edit', 'printer.view'] as $permission) {
            Authorization::assertPermission($permission);
        }
        if (!self::supported()) {
            throw new \RuntimeException(_('The host printer assignment schema is not installed.'), 503);
        }
    }

    /** Read only live, visible catalog entries of the confirmed source. */
    public static function catalog(callable $read, string $server, array $assignments): array
    {
        $wanted = array_fill_keys($assignments, true);
        $entries = [];
        $after = 0;
        $seen = 0;
        $deadline = microtime(true) + RemoteApply::FETCH_SECONDS;
        while ($wanted) {
            $page = $read($after);
            $seen += count($page['data']);
            if ($page['serverId'] !== $server || $seen > RemoteApply::MAX_ROWS) {
                throw new \RuntimeException(_('The printer catalog of the verified source is invalid.'), 409);
            }
            if (microtime(true) >= $deadline) {
                throw new \RuntimeException(_('The source took too long to send its export.'), 504);
            }
            foreach ($page['data'] as $entry) {
                if (isset($wanted[$entry['id']])) {
                    if (Printer::knownType($entry['type']) !== null) {
                        $entries[$entry['id']] = ['name' => $entry['name'], 'type' => $entry['type']];
                    }
                    unset($wanted[$entry['id']]);
                }
            }
            if ($page['next'] === null) {
                break;
            }
            $after = $page['next'];
        }
        return $entries;
    }

    public static function take(
        int $peer,
        string $server,
        int $sourceHost,
        array $record,
        array $catalog,
        callable $pairLock,
        string $review
    ): array {
        $key = ETag::lastingKey();
        return self::$DB->retryTransaction(static function () use (
            $peer, $server, $sourceHost, $record, $catalog, $pairLock, $review, $key
        ): array {
            $pin = $pairLock();
            Authorization::resetCache();
            SiteScope::forgetCaches();
            self::authorize();
            $binding = RemotePull::rows(
                'SELECT rapPin FROM remoteApplyPeers WHERE rapServerID=? AND rapRemoteID=? FOR UPDATE',
                [$server, $peer]
            );
            if ($pin === '' || ($binding[0]['rapPin'] ?? null) !== $pin) {
                throw new \RuntimeException(_('Apply a verified export from this pairing first.'), 409);
            }

            $row = RemoteHostAssignments::lockHost($record['origin']);
            $host = (int)$row['hostID'];
            $name = (string)$row['hostName'];
            $current = RemotePull::rows(
                'SELECT paID,paPrinterID,paIsDefault,paRemoteApplied FROM printerAssoc
                 WHERE paHostID=? ORDER BY paID FOR UPDATE',
                [$host]
            );
            $sources = $record['assignments'];
            $marks = implode(',', array_fill(0, count($sources), '?'));
            $links = !$sources ? [] : RemotePull::rows(
                "SELECT rprSourceID,pID,pAlias,pConfig FROM remotePrinters JOIN printers ON pID=rprLocalID
                 WHERE rprPeerID=? AND rprSourceServer=? AND rprSourceID IN ($marks)
                 ORDER BY rprSourceID FOR UPDATE",
                array_merge([$peer, $server], $sources)
            );
            $linked = array_column($links, null, 'rprSourceID');
            $existing = array_fill_keys(array_column($current, 'paPrinterID'), true);
            $plan = ['host' => $name, 'changes' => [], 'pending' => []];
            $adds = [];
            foreach ($sources as $source) {
                $entry = $catalog[$source] ?? null;
                $link = $linked[$source] ?? null;
                $target = (int)($link['pID'] ?? 0);
                if ($entry === null || $target < 1 || Printer::knownType((string)$link['pConfig']) === null
                    || !Authorization::objectInScope('printer', $target)
                ) {
                    $plan['pending'][] = ['source' => $source, 'name' => $entry['name'] ?? ''];
                    continue;
                }
                if (!isset($existing[$target]) && !isset($adds[$target])) {
                    $adds[$target] = $target;
                    $plan['changes'][] = ['type' => 'add', 'name' => (string)$link['pAlias'], 'source' => $entry['name']];
                }
            }
            $plan['review'] = hash_hmac('sha256', json_encode(
                [(int)self::$FOGUser->get('id'), $peer, $server, $pin, $sourceHost, $record,
                    $host, $current, $catalog, $links, $plan],
                JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE
            ), $key);
            if ($review === '') {
                return $plan;
            }
            if (!hash_equals($plan['review'], $review)) {
                throw new \RuntimeException(_('The assignments changed. Open a new preview before applying.'), 409);
            }
            if ($adds) {
                self::write($host, $name, $server, array_keys($existing), array_values($adds));
            }
            return ['applied' => count($adds)];
        });
    }

    private static function write(int $host, string $name, string $server, array $before, array $adds): void
    {
        foreach ($adds as $target) {
            RemotePull::write(
                'INSERT INTO printerAssoc (paHostID,paPrinterID,paIsDefault,paRemoteApplied) VALUES (?,?,0,1)',
                [$host, $target]
            );
        }
        $audit = Audit::recordAside([
            'type' => 'remote.printer.assignment', 'subjectType' => 'host', 'subjectID' => $host,
            'subjectLabel' => $name, 'permission' => 'host.edit', 'outcome' => Audit::ALLOWED, 'renderable' => 1,
            'text' => sprintf('Applied printer assignments from server %s', $server),
        ]);
        if (1 !== Audit::changes($audit, 'host', $host, [
            'printers' => [implode(',', $before), implode(',', array_merge($before, $adds))],
        ], $name)) {
            throw new \RuntimeException(_('The printer assignment apply could not be audited.'), 500);
        }
        PDODB::afterTransaction(static function ($committed) use ($host, $adds) {
            if ($committed) {
                self::$HookManager->processEvent('ASSOCIATION_UPDATED', [
                    'association' => 'PrinterAssociation', 'owner' => new Host($host), 'item' => 'printer',
                    'added' => $adds, 'removed' => [],
                ]);
            }
        });
    }
}
