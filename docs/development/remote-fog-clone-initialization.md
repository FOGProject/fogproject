# Initialize the export identity of an independent FOG clone

Use the clone operation after restoring a database into a new, independent FOG deployment. When recovering the same logical server, retain its existing export identity and pairings.

1. Keep the clone isolated, stop its web server and FOG workers, and back up the cloned database. Apply the current schema to the clone while it is isolated.
2. Record the export server ID in the clone's `peerExportIdentity` row at `peiSlot = 1`. Connect to the clone's local MariaDB or MySQL socket using a database account with access to that database.
3. Run this command against the clone. The values in the example are synthetic.

```sh
php bin/fog-initialize-clone.php --offline --socket /run/mysqld/mysqld.sock \
  --database fog_clone --expect-server-id 1234567890abcdef1234567890abcdef
```

The command defaults to the `root` database user. Supply `--user` to select a different local database user. For password authentication, `--password-stdin` reads one line from standard input. The command accepts a Unix socket and checks the expected identity again while holding the row lock. `--offline` records the operator's confirmation that the FOG web server and workers have been stopped.

The command generates a new export identity, marks inherited hosts and groups as unknown, and revokes copied API credentials and Remote FOG pairings in one database transaction. A copied host restored from Recently Deleted also has unknown origin. Existing image links remain disabled until an administrator configures the new relationship. `FOG_UUID` retains its value because it names the storage archive.

Review inherited host and group ownership with **These belong to this server**. The server API token is replaced by one that nobody knows, so token requests fail until you make a new one in FOG Settings. Issue fresh API credentials and confirm each peer's pin before restoring connectivity. Webhook endpoints and agent enrollment tokens stay as they were copied: turn off the ones that the clone must not use. Administrators remain responsible for isolating storage, enrollment, and deployment services when making an independent clone.
