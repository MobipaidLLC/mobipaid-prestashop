# Contributing Guidelines

Contributions are welcome! To maintain a clean codebase, seamless collaboration, and predictable release management, please follow the Git branching, code quality, and release workflow outlined below.

---

## Git Branching & Release Workflow

All development follows a strict branching model: `develop-<version>` ➔ `v<version>` ➔ `master`.

### 1. Create a Development Branch

Always branch off from the latest `master` using the `develop-<version>` naming convention (e.g., `develop-1.0.0` or `develop-1.1.4`):

```bash
git checkout master
git pull origin master
git checkout -b develop-1.0.0
```

### 2. Make Changes & Validate

- Implement features, bug fixes, or documentation updates.
- Update the module version numbers across:
  - `mobipaid/mobipaid.php` (`$this->version`)
  - `mobipaid/config.xml` (`<version>`)
  - `mobipaid/src/Api.php` (constant `VERSION`)
  - `changelog.md`
- Add `mobipaid/upgrade/upgrade-<version>.php` when existing stores need new tables, hooks or settings.
- Ensure the tests and coding standard checks pass:
  ```bash
  composer test
  composer test:coverage
  composer lint
  composer lint:compat
  ```

### 3. Commit Changes

Use descriptive, conventional commit messages following the Conventional Commits specification:

```bash
git add .
git commit -m "feat(gateway): add support for api v2 payment response"
```

Common commit prefixes:

- `feat:` New features or capabilities
- `fix:` Bug fixes or hotfixes
- `refactor:` Code restructuring without behavior changes
- `perf:` Performance optimizations
- `chore:` Maintenance, version bumps, or build tasks
- `docs:` Documentation improvements

### 4. Merge to Release Branch

Create a Pull Request or merge your `develop-<version>` branch into the release branch `v<version>` (e.g., `v1.0.0` or `v1.1.4`) for final staging and QA verification:

```bash
git checkout -b v1.0.0
git merge develop-1.0.0
```

### 5. Merge into Master

Once verified and approved on staging, merge the release branch into `master`:

```bash
git checkout master
git merge v1.0.0
git push origin master
```

### 6. Cleanup Temporary Branches

Delete temporary development and release branches both locally and remotely to keep the repository clean:

```bash
# Delete local branches
git branch -d develop-1.0.0
git branch -d v1.0.0

# Delete remote branches (if pushed)
git push origin --delete develop-1.0.0
git push origin --delete v1.0.0
```

### 7. Tag & Publish GitHub Release

Create an annotated release tag on `master` and push it to GitHub:

```bash
git tag -a v1.0.0 -m "Release v1.0.0"
git push origin v1.0.0
```

Draft and publish the formal release notes at:
👉 **[Mobipaid for PrestaShop Releases](https://github.com/MobipaidLLC/mobipaid-prestashop/releases)**

You can automatically generate release notes using:

```bash
node .github/scripts/generate-release-notes.mjs
```

---

## Package

Build the installable archive into `build/`:

```bash
python .github/scripts/build-packages.py
```

The archive is `mobipaid-prestashop-<version>.zip`. Its root holds one `mobipaid/` folder, as the PrestaShop Module Manager expects.

The script also writes the same package as `mobipaid.zip`, the name the PrestaShop Marketplace expects.

The user guide `mobipaid/docs/readme_en.pdf` is printed to PDF from `.github/guide/readme_en.html`; update both together.

Attach `mobipaid-prestashop-<version>.zip` to the GitHub release and submit `mobipaid.zip` through the [PrestaShop Marketplace](https://addons.prestashop.com/).
