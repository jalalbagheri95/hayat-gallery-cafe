import { execFileSync } from 'node:child_process'
import { createHash } from 'node:crypto'
import { cpSync, existsSync, mkdirSync, mkdtempSync, readFileSync, rmSync, statSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { dirname, join } from 'node:path'

const repository = process.env.GITHUB_REPOSITORY || 'jalalbagheri95/hayat-gallery-cafe'
const tag = process.env.RELEASE_TAG || process.env.GITHUB_REF_NAME || `v${JSON.parse(readFileSync('package.json', 'utf8')).version}`
const version = tag.replace(/^v/, '')
const commit = process.env.GITHUB_SHA || execFileSync('git', ['rev-parse', 'HEAD'], { encoding: 'utf8' }).trim()
const builtAt = new Date().toISOString()
const outputDirectory = 'release-output'
const temporaryRoot = mkdtempSync(join(tmpdir(), 'hayat-release-'))

if (!/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?$/.test(version)) {
  throw new Error(`Invalid release version: ${tag}`)
}
if (!existsSync('dist/index.html') || !existsSync('backend/config/release-public.pem')) {
  throw new Error('Build the frontend and install the release public key before packaging.')
}

rmSync(outputDirectory, { recursive: true, force: true })
mkdirSync(outputDirectory, { recursive: true })

function copy(source, destination) {
  if (!existsSync(source)) throw new Error(`Required release input is missing: ${source}`)
  mkdirSync(dirname(destination), { recursive: true })
  cpSync(source, destination, { recursive: true, dereference: false })
}

function copyFrontend(stage) {
  copy('dist', stage)
}

function copyBackend(stage, includeInstallInfrastructure) {
  copy('backend/app', join(stage, 'app'))
  copy('backend/public/api/index.php', join(stage, 'api/index.php'))
  copy('backend/database/migrations', join(stage, 'database/migrations'))
  copy('backend/config/application.example.php', join(stage, 'config/application.example.php'))
  copy('backend/config/release-public.pem', join(stage, 'config/release-public.pem'))

  if (!includeInstallInfrastructure) return

  copy('.htaccess', join(stage, '.htaccess'))
  copy('installer', join(stage, 'install'))
  copy('backend/public/api/.htaccess', join(stage, 'api/.htaccess'))
  copy('backend/app/.htaccess', join(stage, 'app/.htaccess'))
  copy('backend/config/.htaccess', join(stage, 'config/.htaccess'))
  copy('backend/database/.htaccess', join(stage, 'database/.htaccess'))
  copy('backend/bin/.htaccess', join(stage, 'bin/.htaccess'))
  copy('backend/bin/migrate.php', join(stage, 'bin/migrate.php'))
  copy('backend/bin/create-admin.php', join(stage, 'bin/create-admin.php'))
  copy('backend/bin/create-backup-key.php', join(stage, 'bin/create-backup-key.php'))
  copy('backend/uploads/.htaccess', join(stage, 'uploads/.htaccess'))
  copy('backend/storage/.htaccess', join(stage, 'storage/.htaccess'))

  for (const directory of [
    'uploads/images', 'uploads/videos', 'uploads/fonts', 'uploads/documents',
    'storage/logs', 'storage/cache', 'storage/backups', 'storage/releases',
    'storage/update-backups', 'storage/temporary',
  ]) {
    mkdirSync(join(stage, directory), { recursive: true })
  }

  writeFileSync(join(stage, 'README-INSTALL.txt'), [
    'Hayat Gallery Cafe - Installation',
    '',
    'Requirements: PHP 8.3+, MariaDB 10.6+ or MySQL 8.0.16+, PDO MySQL, OpenSSL, Fileinfo, ZIP and Mbstring extensions; cURL or allow_url_fopen for release downloads.',
    'For MySQL with binary logging enabled, the server must set log_bin_trust_function_creators=1 so the installer can create the application triggers.',
    '1. Create an empty MariaDB 10.6+ or MySQL 8.0.16+ database and a dedicated database user in cPanel.',
    '2. Extract all package files into public_html.',
    '3. Enable HTTPS for the subdomain in cPanel and open https://YOUR-DOMAIN/install/.',
    '4. Enter the cPanel database credentials and the first administrator account. The web installer tests the database, creates private configuration and backup key files, runs migrations, and creates the administrator.',
    '5. After installation succeeds, the installer is permanently locked. Open /api/v1/health and verify the application and schema versions.',
    '6. Sign in at /#/admin, create the menu and publish the first snapshot.',
    '7. Ensure the PHP process can write to uploads/ and storage/. Do not make these folders world-writable.',
    '',
    'Never upload config/local.php, config/backup-key.php, installer-state files, database dumps, backups or release private keys to a public repository.',
  ].join('\n') + '\n')
}

function makeArchive(stage, archiveName) {
  const archivePath = join(outputDirectory, archiveName)
  execFileSync('php', ['scripts/create-zip.php', stage, join(process.cwd(), archivePath)], { stdio: 'inherit' })
  const bytes = statSync(archivePath).size
  const sha256 = createHash('sha256').update(readFileSync(archivePath)).digest('hex')
  return { file: archiveName, url: `https://github.com/${repository}/releases/download/${tag}/${archiveName}`, size: bytes, sha256 }
}

try {
  const installStage = join(temporaryRoot, 'install')
  const updateStage = join(temporaryRoot, 'update')
  mkdirSync(installStage, { recursive: true })
  mkdirSync(updateStage, { recursive: true })

  copyFrontend(installStage)
  copyBackend(installStage, true)
  copyFrontend(updateStage)
  copyBackend(updateStage, false)

  const installArchive = makeArchive(installStage, `hayat-gallery-cafe-install-${tag}.zip`)
  const updateArchive = makeArchive(updateStage, `hayat-gallery-cafe-update-${tag}.zip`)
  const manifest = {
    manifest_version: 1,
    product: 'hayat-gallery-cafe',
    version,
    commit,
    built_at: builtAt,
    min_php: '8.3.0',
    min_mariadb: '10.6.0',
    min_mysql: '8.0.16',
    schema_min: 7,
    schema_max: 8,
    schema_target: 8,
    release_notes_url: `https://github.com/${repository}/releases/tag/${tag}`,
    update_archive: updateArchive,
    install_archive: installArchive,
  }
  writeFileSync(join(outputDirectory, 'hayat-gallery-cafe.manifest.json'), JSON.stringify(manifest, null, 2) + '\n')

  // Manual packages embed the manifest and are not self-hashed; online packages
  // retain the detached-signature + external SHA-256 verification flow.
  const manualStage = join(temporaryRoot, 'manual-update')
  cpSync(updateStage, manualStage, { recursive: true, dereference: false })
  writeFileSync(join(manualStage, 'release-manifest.json'), JSON.stringify(manifest, null, 2) + '\n')
  const manualArchive = makeArchive(manualStage, `hayat-gallery-cafe-manual-update-${tag}.zip`)
  console.log(`Created install, online update, manual update and manifest for ${tag}`)
} finally {
  rmSync(temporaryRoot, { recursive: true, force: true })
}
