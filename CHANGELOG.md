# Changelog

## [1.0.1](https://github.com/nlemoine/wp-cli-move/compare/1.0.0...1.0.1) (2026-12-26)


### Bug Fixes

* include multisite subdomains in same-host scheme changes ([#20](https://github.com/nlemoine/wp-cli-move/issues/20)) ([b1a5712](https://github.com/nlemoine/wp-cli-move/commit/b1a5712a9abf7350b912b08b15eaf718ca61cf86))
* replace http and https links of multisite subdomains ([#22](https://github.com/nlemoine/wp-cli-move/issues/22)) ([8eed8cf](https://github.com/nlemoine/wp-cli-move/commit/8eed8cf60186110febafba5300e7fdffa5562af1))


### Miscellaneous Chores

* list every synced content in the composer description ([76f0c11](https://github.com/nlemoine/wp-cli-move/commit/76f0c11ced3f623a4e4c1d891bde8884e19aa568))

## [1.0.0](https://github.com/nlemoine/wp-cli-move/compare/0.2.0...1.0.0) (2026-12-10)


### ⚠ BREAKING CHANGES

* `--disable-compress` is now `--no-compress`.
* backups are stored in .wp-move/backups instead of the project root, under a new name. Backups made by previous versions are left where they are.
* `wp move push` asks for confirmation. Scripts must pass --yes, without it a push with no one to answer stops before doing anything.
* the output of pull and push changed, and the --v and --vv flags of push are gone (they were documented but did nothing), use --verbose.
* PHP 8.1 is no longer supported.

### Features

* ask before a push ([275bc17](https://github.com/nlemoine/wp-cli-move/commit/275bc17183b9a9c78c123e5b6b123adb89da8057))
* color the stage names in the step titles ([fd40596](https://github.com/nlemoine/wp-cli-move/commit/fd405961147445d950b1697668e45777b6e83bee))
* declare hooks inside an alias ([c194daf](https://github.com/nlemoine/wp-cli-move/commit/c194daf3af0d109ab9d1e00fb730126aefb4c9cb))
* forbid some syncs of a stage, as Wordmove does ([2bc3e6e](https://github.com/nlemoine/wp-cli-move/commit/2bc3e6e7f92e3d7ba43a4d63fecb3cf176a9e3d5))
* indent what a step reports by two spaces ([07e3987](https://github.com/nlemoine/wp-cli-move/commit/07e3987e44a4a80431c829783ee1c55d5036a36d))
* keep only the newest backups of each stage ([63f000d](https://github.com/nlemoine/wp-cli-move/commit/63f000d439b9880023b4e906a55347f469d8b5b0))
* leave tables out of a database sync ([8d82429](https://github.com/nlemoine/wp-cli-move/commit/8d8242980a8fb6b59b84cd9ae68eea518632d541))
* mark each step instead of printing a stage column ([db3ae4f](https://github.com/nlemoine/wp-cli-move/commit/db3ae4ffcbfd7687fc652c22432e9f0e74dcd907))
* name the directory steps after the direction ([b492b05](https://github.com/nlemoine/wp-cli-move/commit/b492b05ab69305d13cc503d251243984ba86f6f3))
* protect a stage from pushes and restores ([9163756](https://github.com/nlemoine/wp-cli-move/commit/916375637d0486db211c2eea18543d4ac254f568))
* refuse to import a dump mysqldump did not finish ([47d100c](https://github.com/nlemoine/wp-cli-move/commit/47d100ce703f421ddb5070a3cc1a472ca04edbc1))
* rename --disable-compress to --no-compress ([c7201db](https://github.com/nlemoine/wp-cli-move/commit/c7201db70c01239265fef04cebfc6e6d752e537d))
* report a sync as named steps ([b872c11](https://github.com/nlemoine/wp-cli-move/commit/b872c117b3302897e82eb73b345923bd5233eea8))
* restore a database backup ([a12dc48](https://github.com/nlemoine/wp-cli-move/commit/a12dc48e42e4cfdd3908da4fbffb6f572b43ebfd))
* run hooks before and after a pull or a push ([f6d70f8](https://github.com/nlemoine/wp-cli-move/commit/f6d70f87afbfbe127fdd4e14f353cc001f47b3e9))
* separate the steps with an empty line ([2781c1d](https://github.com/nlemoine/wp-cli-move/commit/2781c1d156a9a3c59def39d0f07060a4b1d7296f))
* show the backup path relative to the working directory ([5cb1ff2](https://github.com/nlemoine/wp-cli-move/commit/5cb1ff2540ddfe0cec6fa60a478aaba29628c5b6))
* show the running step live on a terminal ([6620c93](https://github.com/nlemoine/wp-cli-move/commit/6620c93a911a6ea80bab4fb878b8718a8b84f501))
* store backups in their own directory ([1c442f3](https://github.com/nlemoine/wp-cli-move/commit/1c442f32c2fb611c8b60aaba78b0d71eea1ca8d9))
* sync themes, plugins, mu-plugins and languages ([1aee3ef](https://github.com/nlemoine/wp-cli-move/commit/1aee3ef7ed69def5c03b78ccba9fae6bacb2eaf8))
* tell what each step did and dim the command lines ([15f7c15](https://github.com/nlemoine/wp-cli-move/commit/15f7c15fc92be57dd4f30d845e3ba2e374f6e963))


### Bug Fixes

* accept yes as an answer to the confirmation ([8a353a2](https://github.com/nlemoine/wp-cli-move/commit/8a353a2dd942874a89ff85b1f82ff00bc9da2412))
* check more of what a stage gives before using it ([d4a4ea1](https://github.com/nlemoine/wp-cli-move/commit/d4a4ea1b38dd743ec70295213ed200de27efb0ff))
* clean errors and warnings before they reach the terminal ([7efcf9f](https://github.com/nlemoine/wp-cli-move/commit/7efcf9f043295cf83b9347bad6307908bbda6ba3))
* copy symbolic links that point outside the synced directory ([d9b1b28](https://github.com/nlemoine/wp-cli-move/commit/d9b1b2874cc69b3cedb085f431462da3f1390310))
* do not load the dependencies of a checkout into a project ([9f36165](https://github.com/nlemoine/wp-cli-move/commit/9f361657fb6f9a7a060d0f9f88f2bfef09765def))
* do not pass --quiet on to the commands wp move reads ([5c49c40](https://github.com/nlemoine/wp-cli-move/commit/5c49c40706247961ddfdd120598ee2e7bc823606))
* fail a push whose local database could not be restored ([53df76b](https://github.com/nlemoine/wp-cli-move/commit/53df76b95076ae177c93c6f10ef4d50151e009c7))
* fail when the confirmation of a push gets no answer ([f37e2da](https://github.com/nlemoine/wp-cli-move/commit/f37e2dae2240525c8d9c906f9017de203ef2acf6))
* give the local temporary dump a unique name ([db8b5c0](https://github.com/nlemoine/wp-cli-move/commit/db8b5c04c6227219ebf0216b3e041a3c290495e8))
* hide the temporary dump from web servers ([9281920](https://github.com/nlemoine/wp-cli-move/commit/92819206679760c8046a9dd60424c6447778333c))
* ignore backups dated in the future when keeping the newest ([cd05f77](https://github.com/nlemoine/wp-cli-move/commit/cd05f776e3da2582a200cacb9508e0be3931dc3d))
* keep every backup a restore or a failed sync may need ([eaa606f](https://github.com/nlemoine/wp-cli-move/commit/eaa606fac5bbc00c88de95f759399ddd7c2a0f0f))
* keep only the end of a long command output ([8a9666f](https://github.com/nlemoine/wp-cli-move/commit/8a9666ff253303b7c762b6af62e197ede6f423cb))
* keep percent signs in the alias menu ([b55880f](https://github.com/nlemoine/wp-cli-move/commit/b55880f29358c2907ba94c9e4eb38ad032e88edd))
* keep the last line of a dump whatever wp-cli.yml sets ([3c67475](https://github.com/nlemoine/wp-cli-move/commit/3c67475830007932f343e1da0b99424aab40e026))
* list the tables to leave out safely ([a6930d7](https://github.com/nlemoine/wp-cli-move/commit/a6930d7422d53282454b8a2be7c21a1a73668515))
* never expand environment placeholders in a command line ([4037030](https://github.com/nlemoine/wp-cli-move/commit/4037030ccb6d599dad10e965e3bd3ff0c590e529))
* never hand WP-CLI a host it would read as an option ([bd86797](https://github.com/nlemoine/wp-cli-move/commit/bd86797f29217466b862535014b05d5c6b7b89e2))
* never pull a directory outside the project ([911857e](https://github.com/nlemoine/wp-cli-move/commit/911857e797f108eeb469ec548dad4e457e550118))
* never pull onto the project root or a WordPress install ([ac1bcc7](https://github.com/nlemoine/wp-cli-move/commit/ac1bcc7d7b1c04efa47803569643317b3d54e5ac))
* normalize home URLs before replacing them ([1268b9d](https://github.com/nlemoine/wp-cli-move/commit/1268b9d2f107f4f8cf1f4f0627963619e7d4f44d))
* read the piped dump in a container without a TTY ([c75c820](https://github.com/nlemoine/wp-cli-move/commit/c75c8202bf131d7b5474451f3f1829f7c2420176))
* refuse a directory path that is not absolute ([aa14b34](https://github.com/nlemoine/wp-cli-move/commit/aa14b34586e7515885000774c6cc3bc05559214c))
* refuse a remote path rsync cannot pass to the remote shell ([3b19954](https://github.com/nlemoine/wp-cli-move/commit/3b19954f95eff9a76aa5dcda5a30afc7486418f5))
* refuse to restore a damaged compressed backup ([4a1a66a](https://github.com/nlemoine/wp-cli-move/commit/4a1a66a3c50ecd9f7436935e165f961afa2470e2))
* remove the extracted copy when a local restore fails ([1db38b5](https://github.com/nlemoine/wp-cli-move/commit/1db38b5a82f5a4b8f145f3e48e0daa40913f495c))
* resolve a backups path starting with a tilde from the home directory ([ab223de](https://github.com/nlemoine/wp-cli-move/commit/ab223dee6d0a74ad39c8d60c15ddc6ae34e2bb25))
* restore the local database when a push is interrupted ([c6607a3](https://github.com/nlemoine/wp-cli-move/commit/c6607a325e9e917fe7257857698a47af138a23d7))
* run a hook with a shell expansion entirely on its stage ([c7d596e](https://github.com/nlemoine/wp-cli-move/commit/c7d596e5186f2bfc2ae6fb10cd8c5882537bdac1))
* run one copy of the package when it is installed twice ([19624d9](https://github.com/nlemoine/wp-cli-move/commit/19624d9c11a09f7524a1af106b6857782222b4fe))
* run shell commands with the environment of the caller ([1dcf8f5](https://github.com/nlemoine/wp-cli-move/commit/1dcf8f5f4edb03598f2afcdb867f81041aba12f6))
* stop asking mysqldump for every tablespace ([eec7dcd](https://github.com/nlemoine/wp-cli-move/commit/eec7dcd89de8fd39fa16a3a424bf151c803f5f81))
* stop when the export of a backup fails ([3d0959a](https://github.com/nlemoine/wp-cli-move/commit/3d0959a2c0fd324850f225fe1b6cbcf3fe6726a5))
* stop when the list of sites cannot be read ([0fa3da5](https://github.com/nlemoine/wp-cli-move/commit/0fa3da550adf8295cd3efb4746a5e7ae23ab8d85))
* sync with an alias that is another install on this machine ([f0445db](https://github.com/nlemoine/wp-cli-move/commit/f0445dbcfdf37794574605fa04893e2f0778c4e7))
* take only WP-CLI's answer for a single site ([c7b2bc2](https://github.com/nlemoine/wp-cli-move/commit/c7b2bc201be6678c97079696427ed7bf4dc9c23d))


### Performance Improvements

* clean the output of commands only for --debug ([0780db1](https://github.com/nlemoine/wp-cli-move/commit/0780db171ce0ed132018ebee0e3063ca5b81b6f6))


### Build System

* require PHP 8.2 ([90db7bc](https://github.com/nlemoine/wp-cli-move/commit/90db7bc7f4bd941a495eac7f17b662561512eb9c))

## [0.2.0](https://github.com/nlemoine/wp-cli-move/compare/0.1.3...0.2.0) (2026-12-03)


### Features

* honor alias SSH options in rsync and db push ([49b085a](https://github.com/nlemoine/wp-cli-move/commit/49b085afba4ac460469b2fea35b095b3c71a45b7))
* honor root-level SSH settings and WP-CLI 3 ssh-args rules ([ba93530](https://github.com/nlemoine/wp-cli-move/commit/ba935307d5515f2d0f2f8f6f1d804b21c87702ff))
* sync to a destination without a working install ([84d3697](https://github.com/nlemoine/wp-cli-move/commit/84d369753f2f02761da1d5c61d8eb7ce6ad8257a))


### Bug Fixes

* keep percent signs of SSH options in database pushes ([d907cab](https://github.com/nlemoine/wp-cli-move/commit/d907cab7ffdace7ab9d0a1e99991e8c527e784c0))
* keep the local database untouched on push --dry-run ([26c8c94](https://github.com/nlemoine/wp-cli-move/commit/26c8c94b8719483852d2ef4e1a3f7db166c74392))
* pass global parameters after the alias in remote commands ([b68eead](https://github.com/nlemoine/wp-cli-move/commit/b68eead70d38fc07154ca59ab1a4ff091146bede))
* quote rsync transport options for rsync's own parser ([de9d04a](https://github.com/nlemoine/wp-cli-move/commit/de9d04a379519e0cd814c61f15d532ec9e7b1594))
* read the home option when WP_HOME is not defined ([c75d944](https://github.com/nlemoine/wp-cli-move/commit/c75d944e7521e1c0c7f4d0a93da12c8595d2a625))
* replace subdomain site URLs across the whole network ([942cb65](https://github.com/nlemoine/wp-cli-move/commit/942cb655515f3159e3f8610b93d8cc2172c1dc51))
* replace URLs in plugin tables on single sites too ([a1a1130](https://github.com/nlemoine/wp-cli-move/commit/a1a1130fde530bfd7c39cbdaf7a268a26aac9ed5))
* report aliases that cannot be reached over SSH ([20f73ee](https://github.com/nlemoine/wp-cli-move/commit/20f73eeb4cadf6f212aa42658b985e3aae19c846))
* resolve aliases on WP-CLI 3 ([91be082](https://github.com/nlemoine/wp-cli-move/commit/91be082efd445fc887095cc0eca60be7df495b5a))
* restore the local database when a push fails ([582fe08](https://github.com/nlemoine/wp-cli-move/commit/582fe083332adfd635777e653dec008e34c6ad4f))
* run container alias commands in the alias path on WP-CLI 3 ([deb9b0a](https://github.com/nlemoine/wp-cli-move/commit/deb9b0ad483c11eb827b571b1ef24d54a85c3a3a))
* run move once wp-config.php is loaded ([7554a44](https://github.com/nlemoine/wp-cli-move/commit/7554a44c2ae6f5b4c4b6a830fcb8184ca4de38e0))
* show stdout when a failed command prints nothing on stderr ([d51aae0](https://github.com/nlemoine/wp-cli-move/commit/d51aae0ec7cb281152cb4d1ff09686e29102638e))
* stop failing on WP-CLI 3 aliases that hold list settings ([84afabb](https://github.com/nlemoine/wp-cli-move/commit/84afabb4db31aafea9e5508c046cc16e687506f1))


### Miscellaneous Chores

* add GitHub Sponsors to composer funding ([6ca8b16](https://github.com/nlemoine/wp-cli-move/commit/6ca8b16c6ecb5366e0d172d6d5881c75a8f55d75))
* allow WP-CLI 3 dev dependencies ([a611f4e](https://github.com/nlemoine/wp-cli-move/commit/a611f4e92263c87f3ba68f9b590a26c5ea4b3b44))
* drop the deprecated setAccessible() call ([9f05b2e](https://github.com/nlemoine/wp-cli-move/commit/9f05b2e36dc35290fdc95b1ee1bd5e51eb5ee3b5))
* match the assoc_args_to_str PHPStan ignore on any value type ([d4b3526](https://github.com/nlemoine/wp-cli-move/commit/d4b35269edca48bd6685b805f73f38a05d0e47f2))
* release 0.2.0 ([37d0d46](https://github.com/nlemoine/wp-cli-move/commit/37d0d4651dd00e0c1ce4d310c17880c40c7d8abf))

## [0.1.3](https://github.com/nlemoine/wp-cli-move/compare/0.1.2...0.1.3) (2026-06-17)


### Bug Fixes

* build rsync transport without double-escaping rsh ([a742237](https://github.com/nlemoine/wp-cli-move/commit/a74223711e1f3f1c10ad9e2508b81fa9155519c7))
* force non-interactive ssh for db push, add unit tests ([46e7e06](https://github.com/nlemoine/wp-cli-move/commit/46e7e06566cd4a447d4ba17b3f0243c8f0cbf75e))

## [0.1.2](https://github.com/nlemoine/wp-cli-move/compare/0.1.1...0.1.2) (2026-06-10)


### Features

* support multisite installations ([1956e87](https://github.com/nlemoine/wp-cli-move/commit/1956e874e3f9306afc9936acb6f6555e89535ebf))


### Bug Fixes

* phpstan errors on PHP 8.5 ([b13b4fc](https://github.com/nlemoine/wp-cli-move/commit/b13b4fce1351d6ae888feb2dc9765c1f4ff62cac))

## [0.1.1](https://github.com/nlemoine/wp-cli-move/compare/0.1.0...0.1.1) (2025-05-16)


### Bug Fixes

* Generate SSH command broken in WP-CLI 2.12 ([f969d6f](https://github.com/nlemoine/wp-cli-move/commit/f969d6f257f21b68a691eec76992a6d3175a8b68))
* Generate SSH command broken in WP-CLI 2.12 ([cfdaabd](https://github.com/nlemoine/wp-cli-move/commit/cfdaabd96cc1ad0a5f838f4148e0c792d4955ccc))


### Miscellaneous Chores

* Add `phpstan` composer script ([01655e3](https://github.com/nlemoine/wp-cli-move/commit/01655e348db78e8a554fc5948682660027f9fd3e))
* Update PHPStan ([49cd6a5](https://github.com/nlemoine/wp-cli-move/commit/49cd6a577ba07a1ca3b96acd095a1efccec68027))
