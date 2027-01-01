# Backup on a New Machine

This note explains how to make the backup work on a new machine.

The `proars_backup` user and its grants are set up in [docs/backup-db-user-setup.md](backup-db-user-setup.md).

Steps:

1. Create the `proars_backup` user and its grants. See the setup doc.
2. Write the identity file at `C:\Users\yunemar\.proars\db-backup.cnf`.
3. Restrict the identity file permissions.
4. Verify the connection with a test query.
5. Run the backup script.

See `docs/backup-db-user-setup.md` for the full steps.
