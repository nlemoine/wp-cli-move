# Changelog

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
