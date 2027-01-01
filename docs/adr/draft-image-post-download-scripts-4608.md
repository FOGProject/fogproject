# An image can add ordered FOS post-download scripts

## Status

Proposed for FOG 1.10. The maintainer approved the architecture with the changes below. [Review in #4608](https://github.com/FOGProject/fogproject/issues/4608#issuecomment-8254206018)

## Context

[ADR 0047](https://github.com/FOGProject/fogproject/blob/14a2aee4250cdcca4b9b3afd8080ba9e19a3ca16/docs/adr/0047-the-scripts-fos-runs-as-root-live-on-the-fog-server.md) serves root-run scripts from a native store. A storage group can own a post-download tree or use another group's tree through Storage Sync. Deployments already run the group's dispatcher after restore. A separate list lets administrators add actions for the image a task actually restores.

## Decision

- Each image can hold an ordered list of existing top-level post-download files per effective script owner. A reference is the owner and the exact filename, with an enabled flag. Groups that share a tree share a list. Independent owners can select distinct files. The deployed image and the final storage node or multicast sender determine which list applies. The image's Scripts tab shows the applicable owners.
- A list change requires both `postdownload.edit` and `image.edit` and the relevant Site and script-owner scope. This applies to adding, removing, reordering, enabling, and disabling entries in the UI and REST API. A user with `image.edit` alone can read the assignments within scope. Audit successful changes through the native audit trail.
- At task creation, validate enabled references and report the script and storage group if a required file is unavailable. Freeze the selected references and their order with the task. Where native source selection can still change, keep the validated per-owner references and bind the final owner before admission. FOS gets file sizes and SHA-256 from the native listing on each boot and verifies the staged bytes. An edit made after queuing can therefore be used on the next boot. A missing file or an integrity failure stops that client before its first write or multicast admission.
- A task with required image scripts requires a FOS client that understands the list. Native admission stops an older client and asks the operator to update FOS. An image without active assignments follows its existing path.
- After restore, run the existing storage group dispatcher, then the image's scripts in order, then native Early Hostname Change (including [#4568](https://github.com/FOGProject/fogproject/issues/4568)), then the existing completion workflow. A failed image script stops the list and fails the affected task. Record the cause and preserve the restored data. Other multicast participants complete independently. Image scripts have no execution time limit. Retrying result delivery does not run a script again.
- Keep assignments through Recently Deleted and restore them with the image after checking access and availability. Permanent image deletion removes the references. The script files and revision history stay in the native store. A referenced script cannot be deleted while active, disabled, or archived image assignments refer to it.

## Scope

This decision covers native FOS post-download assignments for images. Templates, hardware models, hosts, host groups, pre-capture, and other execution points are deferred. [#4495](https://github.com/FOGProject/fogproject/issues/4495), [#4568](https://github.com/FOGProject/fogproject/issues/4568), and the plugin architecture in [#4462](https://github.com/FOGProject/fogproject/issues/4462) can proceed independently.
