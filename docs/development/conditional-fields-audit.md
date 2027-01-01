# Conditional fields: the audit

The form fields whose relevance or requirement depends on the value of another
field (#3385), in core and in every plugin of FOGProject/fog-plugins. A field
marked `yes` in the last column uses the shared rule of `conditional-fields.md`.
A later change that converts a page updates its rows here.

The audit reads core as it is on `working-1.9` at `79e5c9fa73`, and fog-plugins
at `3093455c40`, both from 2026-12-22. It lists 175 core fields and 24
plugin fields. `cleanBootEntries` (#3567), `wimRecovery` (#3578),
`replicationIP` and `replicationFallback` (#4248) are newer than that commit.
The last column of the plugin rows is as of FOGProject/fog-plugins#87.

## Method

The list is the union of two passes over each repo.

- **The browser.** Every change, click and input handler, and every
  initializer, in `management/js/fog/**` and in each plugin's `js/**` that
  shows, hides, enables, disables or sets `required` on a field because of
  another field's value. The search terms are `d-none`, `show`, `hide`,
  `toggle`, `toggleClass`, `slideUp`, `slideDown`, `fadeIn`, `disabled`,
  `required` and `setContainerDisable`. Each hit was opened.
- **The server.** Every check in a page's save handler, or in a model's
  `save()`, that tests one field's value before it requires, refuses, ignores
  or clears another. This pass also takes a field whose help text says that it
  matters only for some value of another field, and a FOG setting that its
  reader ignores while another setting is off.

What the columns mean:

- **required when it applies**: the field must hold a value for the feature to
  work, or the server refuses it empty.
- **server enforces it today**: the server refuses an empty value while the
  controller matches. `no` includes a server that ignores the field, that
  fills in a default, or that only refuses a value in the wrong state.

## Core

| repo | page | field | controlling field and values | required when it applies | server enforces it today | converted in this PR |
|---|---|---|---|---|---|---|
| fogproject | Image add / edit / create modal | `imagetype` | engine = partclone (hidden for wim) | yes | yes | yes |
| fogproject | Image add / edit / create modal | `imagepartitiontype` | engine = partclone (hidden for wim) | no | no | yes |
| fogproject | Image add / edit / create modal | `imagemanage` | engine = partclone (hidden for wim) | no | no | yes |
| fogproject | Image add / edit / create modal | `compression` | engine = partclone (hidden for wim) | no | no | yes |
| fogproject | Image add / edit / create modal | `wimCompress` | engine = wim | yes | yes | yes |
| fogproject | Image add / edit / create modal | `wimRecovery` | engine = wim | no | no | yes |
| fogproject | Image add / edit / create modal | `cleanBootEntries` | engine = partclone (hidden and disabled for wim, so it stores Off; the server ignores it for wim) | no | no | yes |
| fogproject | Image edit, Boot PIN modal | `image-boot-pin-amount` | image-boot-pin-expires-at empty (disabled when set) | no | no | yes |
| fogproject | Image edit, Boot PIN modal | `image-boot-pin-unit` | image-boot-pin-expires-at empty (disabled when set) | no | no | yes |
| fogproject | Printer add / edit / create modal | `ip` | printertype = Local, required; Cups, optional | yes | yes | yes |
| fogproject | Printer add / edit / create modal | `port` | printertype = Local or iPrint (blank becomes 9100) | no | no | yes |
| fogproject | Printer add / edit / create modal | `inf` | printertype = Cups, Local | no | no | yes |
| fogproject | Printer add / edit / create modal | `model` | printertype = Local | no | no | yes |
| fogproject | Snapin add / edit / create modal | `args` | packtype = 0 | no | no | yes |
| fogproject | Snapin add / edit / create modal | `argTypes` | packtype = 0 | no | no | yes |
| fogproject | Snapin add / edit / create modal | `packTypes` | packtype = 1 | no | no | yes |
| fogproject | Snapin add / edit / create modal | `snapinfileexist` | snapinfile = no file uploaded | yes | yes | yes |
| fogproject | Snapin add / edit / create modal | `rerunLimit` | returnCodes contains reboot_rerun | no | no | no: the rule cannot express "a list contains reboot_rerun" |
| fogproject | Software add / edit / create modal | `versionPolicy` | backend not flatpak or snap (value pinned refused) | no | no | no: the backend removes one option, not the field |
| fogproject | Software add / edit / create modal | `version` | versionPolicy = pinned | yes | yes | yes |
| fogproject | Software add / edit / create modal | `installSnapin` | backend = snapin | yes | yes | yes |
| fogproject | Software add / edit / create modal | `uninstallSnapin` | backend = snapin and state = absent | yes | yes | yes |
| fogproject | Software add / edit / create modal | `detectType` | backend = snapin | yes | yes | yes |
| fogproject | Software add / edit / create modal | `detectValue` | backend = snapin | yes | yes | yes |
| fogproject | Software add / edit / create modal | `revision` | backend = snapin | no | no | yes |
| fogproject | Software add / edit / create modal | `cache` | backend = winget and source empty or `winget`; the server also ignores it while AGENTRELEASESYNCGLOBALENABLED is off | no | no | no: the server compares the source without case or edge spaces, and reads a setting that is not on the page |
| fogproject | User add / create modal | `password` | apionly unchecked (hidden, disabled, not required when checked) | yes | yes | yes |
| fogproject | User add / create modal | `password_name` | apionly unchecked (same) | yes | yes | yes |
| fogproject | User edit, OAuth client create modal | `newclientscopes[]` | newclientmode = custom; cells also disabled by the grid Administrator box or the row All box | yes | yes | yes |
| fogproject | API Tokens page and User edit, Issue Token modal | `newtokenscopes[]` | newtokenmode = custom; cells also disabled by the grid Administrator box or the row All box | yes | yes | yes |
| fogproject | Role edit, Permissions tab | `permission[]` | allperm unchecked (checked and disabled when on) | no | no | yes |
| fogproject | Role edit, Task Types tab | `tasktype[]` | tasktypeall unchecked (checked and disabled when on) | no | no | yes |
| fogproject | Host page, agent enrollment token mint modal | `tokenUses` | tokenUnlimited unchecked (disabled when checked) | yes | yes | yes |
| fogproject | Host add / create modal / AD tab | `domainname` | domain checked | yes | no | yes, shown only. Not required: a directory default, a group action or Mass Edit can leave it empty, and the join-account hook can supply the account |
| fogproject | Host add / create modal / AD tab | `ou` | domain checked | no | no | yes |
| fogproject | Host add / create modal / AD tab | `domainuser` | domain checked | yes | no | yes, shown only. Not required: a directory default, a group action or Mass Edit can leave it empty, and the join-account hook can supply the account |
| fogproject | Host add / create modal / AD tab | `domainpassword` | domain checked | yes | no | yes, shown only. Not required: a directory default, a group action or Mass Edit can leave it empty, and the join-account hook can supply the account |
| fogproject | Host add / edit / create modal | `kernel` | kernel-picker = __fog_manual__, or a stored name not in the list (hidden otherwise) | no | no | no: the text input shares its row with its picker, the edit-conflict code reads its d-none class, and Mass Edit and FOG Settings share the renderer |
| fogproject | Host add / edit / create modal | `init` | init-picker = __fog_manual__, or a stored name not in the list (hidden otherwise) | no | no | no: the text input shares its row with its picker, the edit-conflict code reads its d-none class, and Mass Edit and FOG Settings share the renderer |
| fogproject | Host AD tab | `rejoin_target_guid` | rejoin_confirm_target checked | yes | yes | no: a hidden input inside the candidate panel, with no visible field |
| fogproject | Host AD tab | `rejoin_allow_create` | rejoin_clear_review and rejoin_clear_intent unchecked (otherwise ignored) | no | no | yes |
| fogproject | Host AD tab | `rejoin_confirm_target` | rejoin_clear_review and rejoin_clear_intent unchecked (otherwise ignored) | no | no | yes |
| fogproject | Host AD tab | `rejoin_retry` | rejoin_clear_review and rejoin_clear_intent unchecked (otherwise ignored) | no | no | yes |
| fogproject | Host list and group, Mass Edit | `value[description]` | action[description] = set (value disabled otherwise) | no | no | yes |
| fogproject | Host list and group, Mass Edit | `value[image]` | action[image] = set (value disabled otherwise) | no | no | yes |
| fogproject | Host list and group, Mass Edit | `value[archID]` | action[archID] = set (value disabled otherwise) | no | no | yes |
| fogproject | Host list and group, Mass Edit | `value[kernel]` | action[kernel] = set (value disabled otherwise); its text input also shows only when its picker = __fog_manual__ | no | no | yes (the picker script still shows the text input) |
| fogproject | Host list and group, Mass Edit | `value[kernelArgs]` | action[kernelArgs] = set (value disabled otherwise) | no | no | yes |
| fogproject | Host list and group, Mass Edit | `value[kernelDevice]` | action[kernelDevice] = set (value disabled otherwise) | no | no | yes |
| fogproject | Host list and group, Mass Edit | `value[init]` | action[init] = set (value disabled otherwise); its text input also shows only when its picker = __fog_manual__ | no | no | yes (the picker script still shows the text input) |
| fogproject | Host list and group, Mass Edit | `value[biosexit]` | action[biosexit] = set (value disabled otherwise) | no | no | yes |
| fogproject | Host list and group, Mass Edit | `value[efiexit]` | action[efiexit] = set (value disabled otherwise) | no | no | yes |
| fogproject | Host list and group, Mass Edit | `value[agentUpdateRing]` | action[agentUpdateRing] = set (value disabled otherwise) | yes | yes | yes (enabled only; the server enforces the value) |
| fogproject | Host list and group, Mass Edit | `value[productKey]` | action[productKey] = set (value disabled otherwise) | no | no | yes |
| fogproject | Host list and group, Mass Edit | `value[autologout]` | action[autologout] = set (value disabled otherwise) | no | no | yes |
| fogproject | Host list and group, Mass Edit | `value[printerLevel]` | action[printerLevel] = set (value disabled otherwise) | no | no | yes |
| fogproject | Host list and group, Mass Edit | `value[softwareLevel]` | action[softwareLevel] = set (value disabled otherwise) | no | no | yes |
| fogproject | Host list and group, Mass Edit | `value[useAD]` | action[useAD] = set (value disabled otherwise) | no | no | yes |
| fogproject | Host list and group, Mass Edit | `value[enforce]` | action[enforce] = set (value disabled otherwise) | no | no | yes |
| fogproject | Host list and group, Mass Edit | `value[agentDesiredVersion]` | action[agentDesiredVersion] = set (value disabled otherwise) | no | no | yes |
| fogproject | Host list and group, Mass Edit | `value[sbenrolled]` | action[sbenrolled] = set (value disabled otherwise) | no | no | yes |
| fogproject | Host list and group, Mass Edit | `value[sbenrollvia]` | action[sbenrollvia] = set (value disabled otherwise) | no | no | yes |
| fogproject | Host list and group, Mass Edit | `value[sbenrollcert]` | action[sbenrollcert] = set (value disabled otherwise) | no | no | yes |
| fogproject | Host list and group, Mass Edit | `value[ADDomain]` | action[ADDomain] = set (value disabled otherwise) | no | no | yes |
| fogproject | Host list and group, Mass Edit | `value[ADOU]` | action[ADOU] = set (value disabled otherwise) | no | no | yes |
| fogproject | Host list and group, Mass Edit | `value[ADUser]` | action[ADUser] = set (value disabled otherwise) | no | no | yes |
| fogproject | Host list and group, Mass Edit | `value[ADPass]` | action[ADPass] = set (value disabled otherwise) | no | no | yes |
| fogproject | Task create form (host, group, host list, Tasks page) | `scheduleSingleTime` | scheduleType = single (and isDebugTask unchecked) | yes | yes | yes |
| fogproject | Task create form (host, group, host list, Tasks page) | `scheduleCronMin` | scheduleType = cron (and isDebugTask unchecked) | yes | yes | yes |
| fogproject | Task create form (host, group, host list, Tasks page) | `scheduleCronHour` | scheduleType = cron (and isDebugTask unchecked) | yes | yes | yes |
| fogproject | Task create form (host, group, host list, Tasks page) | `scheduleCronDOM` | scheduleType = cron (and isDebugTask unchecked) | yes | yes | yes |
| fogproject | Task create form (host, group, host list, Tasks page) | `scheduleCronMonth` | scheduleType = cron (and isDebugTask unchecked) | yes | yes | yes |
| fogproject | Task create form (host, group, host list, Tasks page) | `scheduleCronDOW` | scheduleType = cron (and isDebugTask unchecked) | yes | yes | yes |
| fogproject | Task create form (host, group, host list, Tasks page) | `scheduleType` | isDebugTask unchecked (the instant choice always shows) | yes | yes | yes |
| fogproject | Task create form (host, group, host list, Tasks page) | `shutdown` | isDebugTask unchecked | no | no | yes |
| fogproject | Task create form (host, group, host list, Tasks page) | `diskselect` | scheduleType = instant (refused otherwise); also shown while it is checked | no | no | yes |
| fogproject | Task create form (host, group, host list, Tasks page) | `firmwarefirst` | scheduleType = instant (disabled otherwise, and refused by the server) | no | no | yes |
| fogproject | Task create form (host, group, host list, Tasks page) | `mcastFamily` | scheduleType = instant (non-auto refused otherwise); also shown while it is not Auto | no | no | yes |
| fogproject | Task create form (host, group, host list, Tasks page) | `archiveGeneration` | scheduleType = instant (an archived generation is refused otherwise); also shown while it is not Current | no | no | yes |
| fogproject | Tasks page, multicast Boot PIN modal | `boot-pin-amount` | boot-pin-expires-at empty (disabled when set) | no | no | yes |
| fogproject | Tasks page, multicast Boot PIN modal | `boot-pin-unit` | boot-pin-expires-at empty (disabled when set) | no | no | yes |
| fogproject | Registration Profile add / edit / create modal | `shutdown` | deploy checked (ignored otherwise) | no | no | yes |
| fogproject | iPXE menu add / edit | `keysequence` | hotkey checked | no | no | yes |
| fogproject | iPXE menu add / edit | `default` | submenu unchecked and parentmenu = none (refused otherwise); also shown while it is checked | no | no | yes |
| fogproject | iPXE menu add / edit | `winpe` | submenu unchecked (refused otherwise); also shown while it is not empty | no | no | yes |
| fogproject | iPXE menu add / edit | `params` | submenu unchecked and winpe = none (ignored otherwise) | no | no | yes |
| fogproject | iPXE menu add / edit | `menupassword` | clearpassword not pressed (ignored otherwise) | no | no | no: the flag is a hidden input that a button adds for one post |
| fogproject | iPXE menu add / edit | `keeplegacypassword` | menupassword set (new or stored) and params holds a new password check | yes | yes | no: the script draws the box from the server check of the script and the stored password |
| fogproject | Storage Node add / edit | `pass` | ip, user, sshport or ftpport changed | yes | yes | no: the rule cannot express "changed", and a stored password must not become required |
| fogproject | Storage Node add / edit | `acceptUpload` | serveHttps checked (and a TLS pin exists) | no | no | yes |
| fogproject | Storage Node add / edit | `pullHttps` | isMaster unchecked | no | no | yes |
| fogproject | Storage Node edit | `replicationIP` | isExternal unchecked | no | no | yes |
| fogproject | Storage Node edit | `replicationFallback` | isExternal unchecked, isMaster unchecked, pullHttps checked and replicationIP non-empty | no | no | yes |
| fogproject | Network, DHCP Scope modal | `interface` | kind = direct (hidden for relay, and refused by the server) | yes | yes | yes |
| fogproject | Network, DHCP Scope modal | `router` | family = v4 (hidden for v6, and refused by the server) | no | no | yes |
| fogproject | Network, DNS record modal | `value6` | type = host; required only when value is empty | yes | yes | yes |
| fogproject | Network, DNS record modal | `value` | type = cname or forward, or type = host with value6 empty | yes | yes | yes |
| fogproject | Network Settings | `DHCP6_range_start` | DHCP6_range_end not empty, or DHCP6_slaac = yes, or DHCP6_boot_only = yes | yes | yes | yes |
| fogproject | Network Settings | `DHCP6_range_end` | DHCP6_range_start not empty, or DHCP6_slaac = yes, or DHCP6_boot_only = yes | yes | yes | yes |
| fogproject | Network Settings | `DHCP6_ra` | DHCP6 range set or DHCP6_stateless = yes; required when DHCP6_slaac = yes | yes | yes | yes |
| fogproject | Network Settings | `DHCP6_slaac` | DHCP6_stateless = no and DHCP6 range and DHCP6_ra set | no | no | yes |
| fogproject | Network Settings | `DHCP6_boot_only` | DHCP6_stateless = no and DHCP6 range set; also DHCP6_slaac = yes when the engine is dnsmasq and DHCP6_ra is set | no | no | yes, except the dnsmasq SLAAC condition: the server checks it |
| fogproject | Network Settings | `DHCP6_stateless` | DHCP6 range empty | no | no | yes |
| fogproject | Network Settings | `DHCP_dnsmasq_domain` | DHCP_dnsmasq_dns = yes | no | no | yes |
| fogproject | Network, DHCP Scope modal | `prefix` | family = v4 (read-only and 64 for v6) | yes | yes | no: read-only, not disabled. It must post 64 for v6, and the script sets it |
| fogproject | Kernel page, download modal | `initrd-name` | download-companion checked | yes | yes | yes |
| fogproject | Initrd page, download modal | `kernel-name` | download-companion checked | yes | yes | yes |
| fogproject | Client module, Auto Log Out | `warn` | tme >= 5 | no | no | yes |
| fogproject | FOG Settings | `FOG_AGENT_DESIRED_VERSION` | FOG_AGENT_UPDATE_MODE = pinned; must not be below FOG_AGENT_MIN_VERSION | yes | no | no: every settings save reads it and refuses a pin below the minimum in any mode (`FOGConfigurationPage.php:4083`) |
| fogproject | FOG Settings | `FOG_AGENT_UPDATE_RINGS` | FOG_AGENT_UPDATE_MODE = latest | no | no | no: the Mass Edit ring picker reads it in every mode (`HostManagement.php:8778`) |
| fogproject | FOG Settings | `FOG_PROXY_PORT` | FOG_PROXY_IP not empty | no | no | yes |
| fogproject | FOG Settings | `FOG_PROXY_USERNAME` | FOG_PROXY_IP not empty | no | no | yes |
| fogproject | FOG Settings | `FOG_PROXY_PASSWORD` | FOG_PROXY_IP and FOG_PROXY_USERNAME not empty | no | no | yes |
| fogproject | FOG Settings | `FOG_EMAIL_ADDRESS` | FOG_EMAIL_ACTION on | yes | no | no: the test email form reads it while email is off (`FOGConfigurationPage.php:4608`) |
| fogproject | FOG Settings | `FOG_FROM_EMAIL` | FOG_EMAIL_ACTION on (the test email also reads it) | no | no | no: the test email reads it while email is off (`FOGConfigurationPage.php:4740`) |
| fogproject | FOG Settings | `FOG_PXE_HIDDENMENU_TIMEOUT` | FOG_PXE_MENU_HIDDEN on | no | no | yes |
| fogproject | FOG Settings | `FOG_KEY_SEQUENCE` | FOG_PXE_MENU_HIDDEN on | no | no | yes |
| fogproject | FOG Settings | `FOG_PXE_MENU_TIMEOUT` | FOG_PXE_MENU_HIDDEN off (or menu opened by key) | no | no | no: the hidden menu uses it too, when a key opens the menu (`IpxeBootMenu.php:1044`) |
| fogproject | FOG Settings | `FOG_REGISTRATION_SB_SETUP` | FOG_REGISTRATION_ENABLED on | no | no | yes |
| fogproject | FOG Settings | `FOG_REGISTRATION_SB_CONFIRM_REBOOT` | FOG_REGISTRATION_ENABLED on and FOG_REGISTRATION_SB_SETUP on | no | no | no: FOS asks for it after any db enrollment, and the `sbenroll=true` kernel argument, which a custom iPXE menu entry can carry, enrolls with SB_SETUP off (`secureboot-funcs.sh:1218`, `:1269`; `IpxeBootMenu.php:5082`) |
| fogproject | FOG Settings | `FOG_QUICKREG_AUTOPOP` | FOG_REGISTRATION_ENABLED on | no | no | yes |
| fogproject | FOG Settings | `FOG_QUICKREG_PROD_KEY_BIOS` | FOG_REGISTRATION_ENABLED on | no | no | yes |
| fogproject | FOG Settings | `FOG_QUICKREG_IMG_ID` | FOG_QUICKREG_AUTOPOP on | no | no | yes |
| fogproject | FOG Settings | `FOG_QUICKREG_OS_ID` | FOG_QUICKREG_AUTOPOP on (read-only, made from FOG_QUICKREG_IMG_ID) | no | no | yes |
| fogproject | FOG Settings | `FOG_QUICKREG_IMG_WHEN_REG` | FOG_QUICKREG_AUTOPOP on and FOG_QUICKREG_IMG_ID set | no | no | yes, with registration and AUTOPOP. The rule does not name `FOG_QUICKREG_IMG_ID`: with no image, the reader still answers "No image assigned" (`Registration.php:1304`) |
| fogproject | FOG Settings | `FOG_QUICKREG_GROUP_ASSOC` | FOG_QUICKREG_AUTOPOP on | no | no | yes |
| fogproject | FOG Settings | `FOG_QUICKREG_SYS_NAME` | FOG_QUICKREG_AUTOPOP on | yes | no | yes |
| fogproject | FOG Settings | `FOG_QUICKREG_SYS_NUMBER` | FOG_QUICKREG_AUTOPOP on and FOG_QUICKREG_SYS_NAME holds a number mask | no | no | yes, with registration and AUTOPOP. The rule cannot express "holds a number mask" |
| fogproject | FOG Settings | `FOG_API_TOKEN` | FOG_API_ENABLED on (empty post keeps the stored value) | no | no | no: `RouteAuth.php:312` lets a request with `X-Requested-With: XMLHttpRequest` past the API switch, and it reads this setting |
| fogproject | FOG Settings | `FOG_API_ALLOW_HTTP` | FOG_API_ENABLED on | no | no | no: `RouteAuth.php:312` lets a request with `X-Requested-With: XMLHttpRequest` past the API switch, and it reads this setting |
| fogproject | FOG Settings | `FOG_API_TRUSTED_PROXIES` | FOG_API_ENABLED on | no | no | no: `RouteAuth.php:312` lets a request with `X-Requested-With: XMLHttpRequest` past the API switch, and it reads this setting |
| fogproject | FOG Settings | `FOG_API_REFUSE_LEGACY_AUTH` | FOG_API_ENABLED on | no | no | no: `RouteAuth.php:312` lets a request with `X-Requested-With: XMLHttpRequest` past the API switch, and it reads this setting |
| fogproject | FOG Settings | `FOG_API_RATE_LIMIT_PER_MINUTE` | FOG_API_RATE_LIMIT_ENABLED on | no | no | yes |
| fogproject | FOG Settings | `FOG_API_RATE_LIMIT_ANON_PER_MINUTE` | FOG_API_RATE_LIMIT_ENABLED on | no | no | yes |
| fogproject | FOG Settings | `FOG_API_AUTH_FAIL_LIMIT` | FOG_API_RATE_LIMIT_ENABLED on | no | no | yes |
| fogproject | FOG Settings | `FOG_API_AUTH_FAIL_WINDOW` | FOG_API_RATE_LIMIT_ENABLED on | no | no | yes |
| fogproject | FOG Settings | `FOG_PLUGIN_UI_INSTALL_ENABLED` | FOG_PLUGINSYS_ENABLED on | no | no | no: the plugin upload form reads it and does not test the plugin system (`PluginManagement.php:276`) |
| fogproject | FOG Settings | `PLUGINRUNNERGLOBALENABLED` | FOG_PLUGINSYS_ENABLED on | no | no | no: the runner reads it first, and it picks the idle log line (`PluginRunner.php:342`) |
| fogproject | FOG Settings | `FOG_HOST_IDENTIFY_SMBIOS_IGNORE` | FOG_HOST_IDENTIFY_SMBIOS not off | no | no | no: host replace compares firmware identity in every mode (`HostReplace.php:241`) |
| fogproject | FOG Settings | `FOG_DIRECTORY_LDAP_URI` | FOG_DIRECTORY_PLACEMENT_ENABLED on (a plugin can supply the connection) | yes | no | no: AD rejoin and rename read it with placement off, through `DirectoryPlacement::connection()` (`DirectoryRejoin.php:430`, `DirectoryOperation.php:362`) |
| fogproject | FOG Settings | `FOG_DIRECTORY_BIND_DN` | FOG_DIRECTORY_PLACEMENT_ENABLED on | yes | no | no: AD rejoin and rename read it with placement off, through `DirectoryPlacement::connection()` (`DirectoryRejoin.php:430`, `DirectoryOperation.php:362`) |
| fogproject | FOG Settings | `FOG_DIRECTORY_BIND_PASSWORD` | FOG_DIRECTORY_PLACEMENT_ENABLED on | yes | no | no: AD rejoin and rename read it with placement off, through `DirectoryPlacement::connection()` (`DirectoryRejoin.php:430`, `DirectoryOperation.php:362`) |
| fogproject | FOG Settings | `FOG_DIRECTORY_CA_CERT` | FOG_DIRECTORY_PLACEMENT_ENABLED on | no | no | no: AD rejoin and rename read it with placement off, through `DirectoryPlacement::connection()` (`DirectoryRejoin.php:430`, `DirectoryOperation.php:362`) |
| fogproject | FOG Settings | `FOG_DIRECTORY_BASE_DN` | FOG_DIRECTORY_PLACEMENT_ENABLED on | no | no | no: AD rejoin and rename read it with placement off, through `DirectoryPlacement::connection()` (`DirectoryRejoin.php:430`, `DirectoryOperation.php:362`) |
| fogproject | FOG Settings | `PINGHOSTPORT` | PINGHOSTGLOBALENABLED on | no | no | yes |
| fogproject | FOG Settings | `PINGHOSTTIMEOUT` | PINGHOSTGLOBALENABLED on | no | no | yes |
| fogproject | FOG Settings | `PINGHOSTUSEICMP` | PINGHOSTGLOBALENABLED on | no | no | yes |
| fogproject | FOG Settings | `IMAGEVERIFYSCHEDULE` | IMAGEVERIFYGLOBALENABLED on | no | no | yes |
| fogproject | FOG Settings | `IMAGEVERIFYMAXJOBS` | IMAGEVERIFYGLOBALENABLED on | no | no | yes |
| fogproject | FOG Settings | `IMAGEVERIFYREADLIMIT` | IMAGEVERIFYGLOBALENABLED on | no | no | yes |
| fogproject | FOG Settings | `IMAGEVERIFYREPAIR` | IMAGEVERIFYGLOBALENABLED on | no | no | no: the replicator reads it while verification is off (`FOGService.php:3529`) |
| fogproject | FOG Settings | `IMAGEVERIFYVALIDDAYS` | IMAGEVERIFYGLOBALENABLED on | no | no | no: the deploy policy reads it while verification is off (`ImageIntegrity.php:255`) |
| fogproject | FOG Settings | `IMAGECHUNKINDEX` | IMAGEVERIFYGLOBALENABLED on | no | no | no: the remote server readiness check reads it while verification is off (`RemoteServerManagement.php:1782`) |
| fogproject | FOG Settings | `SYNCREPLICATORIMAGESENABLED` | SYNCREPLICATORGLOBALENABLED on | no | no | no: the remote server readiness check reads it while replication is off (`RemoteServerManagement.php:1752`) |
| fogproject | FOG Settings | `SYNCREPLICATORSNAPINSENABLED` | SYNCREPLICATORGLOBALENABLED on | no | no | yes |
| fogproject | FOG Settings | `SYNCREPLICATORSYNCPATHSENABLED` | SYNCREPLICATORGLOBALENABLED on | no | no | yes |
| fogproject | FOG Settings | `FOG_AUDIT_RETENTION_DAYS` | RETENTIONGLOBALENABLED on | no | no | yes |
| fogproject | FOG Settings | `FOG_HISTORY_RETENTION_DAYS` | RETENTIONGLOBALENABLED on | no | no | yes |
| fogproject | FOG Settings | `FOG_TASKLOG_RETENTION_DAYS` | RETENTIONGLOBALENABLED on | no | no | yes |
| fogproject | FOG Settings | `FOG_USERTRACKING_RETENTION_DAYS` | RETENTIONGLOBALENABLED on | no | no | no: the notice above every page reads it while retention is off (`_checkLoginRetention()` in `Notices.php`) |
| fogproject | FOG Settings | `FOG_HOSTUSERSESSION_RETENTION_DAYS` | RETENTIONGLOBALENABLED on | no | no | yes |
| fogproject | FOG Settings | `FOG_STORAGESCRIPT_HISTORY_RETENTION_DAYS` | RETENTIONGLOBALENABLED on | no | no | yes |
| fogproject | FOG Settings | `FOG_DISKHEALTH_RETENTION_DAYS` | RETENTIONGLOBALENABLED on | no | no | yes |
| fogproject | FOG Settings | `FOG_RECYCLEBIN_RETENTION_DAYS` | RETENTIONGLOBALENABLED on | no | no | no: the Recently Deleted list reads it while retention is off (`RecycleBin.php:1093`) |
| fogproject | FOG Settings | `FOG_NETDISCOVERY_HISTORY_RETENTION_DAYS` | RETENTIONGLOBALENABLED on | no | no | yes |
| fogproject | FOG Settings | `FOG_WEBHOOK_RETENTION_DAYS` | RETENTIONGLOBALENABLED on | no | no | yes |
| fogproject | FOG Settings | `FOG_AGENT_KEEP_VERSIONS` | AGENTRELEASESYNCGLOBALENABLED on | no | no | yes |
| fogproject | FOG Settings | `FOG_MULTICAST_ADDRESS` | MULTICASTGLOBALENABLED on | no | no | yes |
| fogproject | FOG Settings | `FOG_MULTICAST_DUPLEX` | MULTICASTGLOBALENABLED on | no | no | yes |
| fogproject | FOG Settings | `FOG_MULTICAST_BUDGET_ADMISSION` | MULTICASTGLOBALENABLED on | no | no | yes |
| fogproject | FOG Settings | `FOG_TFTP_PXE_KERNEL` | FOG_TFTP_PXE_KERNEL-picker = __fog_manual__, or a stored name not in the list | yes | no | no: the text input shares its row with its picker, the edit-conflict code reads its d-none class, and Mass Edit and FOG Settings share the renderer |
| fogproject | FOG Settings | `FOG_TFTP_PXE_KERNEL_32` | FOG_TFTP_PXE_KERNEL_32-picker = __fog_manual__, or a stored name not in the list | yes | no | no: the text input shares its row with its picker, the edit-conflict code reads its d-none class, and Mass Edit and FOG Settings share the renderer |
| fogproject | FOG Settings | `FOG_TFTP_PXE_KERNEL_ARM` | FOG_TFTP_PXE_KERNEL_ARM-picker = __fog_manual__, or a stored name not in the list | yes | no | no: the text input shares its row with its picker, the edit-conflict code reads its d-none class, and Mass Edit and FOG Settings share the renderer |
| fogproject | FOG Settings | `FOG_PXE_BOOT_IMAGE` | FOG_PXE_BOOT_IMAGE-picker = __fog_manual__, or a stored name not in the list | yes | no | no: the text input shares its row with its picker, the edit-conflict code reads its d-none class, and Mass Edit and FOG Settings share the renderer |
| fogproject | FOG Settings | `FOG_PXE_BOOT_IMAGE_32` | FOG_PXE_BOOT_IMAGE_32-picker = __fog_manual__, or a stored name not in the list | yes | no | no: the text input shares its row with its picker, the edit-conflict code reads its d-none class, and Mass Edit and FOG Settings share the renderer |
| fogproject | FOG Settings | `FOG_PXE_BOOT_IMAGE_ARM` | FOG_PXE_BOOT_IMAGE_ARM-picker = __fog_manual__, or a stored name not in the list | yes | no | no: the text input shares its row with its picker, the edit-conflict code reads its d-none class, and Mass Edit and FOG Settings share the renderer |
| fogproject | FOG Settings | `FOG_MEMTEST_KERNEL` | FOG_MEMTEST_KERNEL-picker = __fog_manual__, or a stored name not in the list | yes | no | no: the text input shares its row with its picker, the edit-conflict code reads its d-none class, and Mass Edit and FOG Settings share the renderer |

## Plugins

| repo | page | field | controlling field and values | required when it applies | server enforces it today | converted in this PR |
|---|---|---|---|---|---|---|
| fog-plugins | ldap: LDAP server add / edit / create modal | `tlsVerify` | isLDAPs checked | no | no | yes |
| fog-plugins | ldap: LDAP server add / edit / create modal | `tlsCaCert` | isLDAPs checked, or it holds a value | no | no | yes |
| fog-plugins | ldap: LDAP server add / edit / create modal | `grpSearchDN` | useGroupMatch checked | no | no | yes |
| fog-plugins | ldap: LDAP server add / edit / create modal | `groupNameAttr` | useGroupMatch checked | yes | no | yes (browser only) |
| fog-plugins | ldap: LDAP server add / edit / create modal | `grpMemberAttr` | useGroupMatch checked | yes | no | yes (browser only) |
| fog-plugins | ldap: LDAP server add / edit / create modal | `nestedGroups` | useGroupMatch checked, or the value is chain | no | no | yes |
| fog-plugins | ldap: LDAP server add / edit / create modal | `nestedDepth` | useGroupMatch checked AND nestedGroups = expand, or it holds a value | no | no | yes |
| fog-plugins | ldap: LDAP server add / edit / create modal | `kerberosRealms` | kerberos checked (also shows while it holds a value) | yes | yes | yes |
| fog-plugins | ldap: LDAP server add / edit / create modal | `bindDN` | kerberos checked | yes | yes | yes (required only; always shown) |
| fog-plugins | ldap: LDAP server add / edit / create modal | `bindPwd` | bindDN non-empty | no | no | yes |
| fog-plugins | ldap: LDAP server add / edit / create modal | `displayNameAttr` | displayNameOn checked | yes | no | yes (browser only) |
| fog-plugins | ldap: LDAP global settings (also FOG settings as FOG_PLUGIN_LDAP_NOMATCH_ROLE) | `nomatchrole` | useGroupMatch unchecked on any LDAP server record (not on this form) | no | no | no: the controller is on another record |
| fog-plugins | ldap: LDAP global settings (also FOG settings as FOG_PLUGIN_LDAP_NESTED_DEPTH) | `nesteddepth` | nestedGroups = expand on any LDAP server record (not on this form) | yes | yes | no: the controller is on another record |
| fog-plugins | ldap: FOG settings page | `FOG_PLUGIN_LDAP_KERBEROS_REDIRECT` | kerberos checked on any LDAP server record (not on this form) | no | no | no: the controller is on another record |
| fog-plugins | oidc: provider edit, General tab | `autoRedirect` | enabled checked | no | no | yes |
| fog-plugins | oidc: provider edit, General tab | `singleLogout` | enabled checked | no | no | yes |
| fog-plugins | oidc: provider edit, General tab | `postLogoutUri` | enabled checked AND singleLogout checked | no | no | yes |
| fog-plugins | directorygroups: Directory Domain add / edit / create modal | `bindPwd` | bindDN not empty | no | no | yes |
| fog-plugins | directorygroups: Directory Domain add / edit / create modal | `joinUser` | joinPwd typed (a stored one does not count) | yes | no | yes (browser only; required only, never hidden) |
| fog-plugins | directorygroups: Directory Domain add / edit / create modal | `joinPwd` | joinUser non-empty and no stored password | no | no | no: a user with no password is a valid state, and the field never hides |
| fog-plugins | directorygroups: Host list mass edit | `value[directorygroups]` | action[directorygroups] = set | yes | yes | yes (core wraps the value; enabled only) |
| fog-plugins | location: Location add / edit / create modal | `storagegroup` | storagenode empty (ignored and overwritten when a node is set) | yes | yes | yes |
| fog-plugins | location: Host list mass edit | `value[location]` | action[location] = set | yes | yes | yes (core wraps the value; enabled only) |
| fog-plugins | ou: Host list mass edit | `value[ou]` | action[ou] = set | yes | yes | yes (core wraps the value; enabled only) |

These plugins have no such field: capone, helloworld, ntfy, pushbullet, slack,
subnetgroup, taskstateedit, tasktypeedit, windowskey, wolbroadcast.

## For the job that converts a page

- **The controller is not on the page.** Three `ldap` rows depend on a field of
  another record. `data-show-when` cannot express them.
- **Some hidden fields are disabled**, so they do not post. The printer type
  sections, the User password and each Mass Edit value declare
  `data-enable-when`. A rule that only shows a field still posts it.
- **FOG Settings hides a setting only when nothing reads it then.** The rules
  are the `when` map of `FOGConfigurationPage::_settingsMeta()`, not attributes
  on the inputs. A search still shows a hidden setting, with a line that says
  why. A row marked `no` names the reader that keeps it on the screen. Before
  you add a rule, find each reader of the setting.
- **FOG Settings has no require rules and no model rules.** Each setting saves
  alone, so "turn it on, then fill it in" must keep working. This covers each
  row marked "required when it applies = yes".
- **`LDAP::save()` enforces the Kerberos rule itself.** The model declares no
  `$databaseFieldsRequiredWhen`. A stored server with a gap can still be saved.
- **A plugin checks that core has `fieldWhen()` before it uses it.** The plugin
  rows need FOG 1.9. On an older core each field shows.
- **The Software version policy is not a model field.** The page turns it into
  the stored version, so a model rule cannot name it.

## Looked at and left out

- A handler that only copies or fills a value: the Active Directory defaults,
  the name-to-path mirror, the snapin templates, the LDAP template, the printer
  copy, and the storage group that a Location node sets.
- A handler that changes a label, or filters the options of a list.
- A lock during a request, a grid selection, a search or filter panel, a
  preview, and a button that is not a field.
- A field that depends on stored state and not on another field: the engine and
  the enabled lock of an image, a snapin file list with no files, a storage
  node password after the first save.
- A field that the task type requires (`account`, `image`, the single snapin).
  The button that opens the form picks the type.
- The on-demand and the scheduled power action. They are separate forms.
- The log file, the log device and the sleep time of a service. The service
  reads them while it is turned off.
- The client module switches, and the network keys that the installed DHCP
  engine makes editable.
- `enabled` on an OIDC provider, which turns off every field of the provider.
  The table lists the two fields whose code tests both.
