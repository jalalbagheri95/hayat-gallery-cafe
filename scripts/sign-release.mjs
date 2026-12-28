import { createPrivateKey, sign } from 'node:crypto'
import { readFileSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'

const manifestPath = join('release-output', 'hayat-gallery-cafe.manifest.json')
const signaturePath = `${manifestPath}.sig`
const privateKeyValue = process.env.RELEASE_SIGNING_PRIVATE_KEY

if (!privateKeyValue || privateKeyValue.trim() === '') {
  throw new Error('RELEASE_SIGNING_PRIVATE_KEY must be configured in the release environment.')
}

const manifest = readFileSync(manifestPath)
const privateKey = createPrivateKey(privateKeyValue.replace(/\\n/g, '\n'))
if (privateKey.asymmetricKeyType !== 'rsa') {
  throw new Error('The release signing key must be an RSA private key.')
}

const signature = sign('RSA-SHA256', manifest, privateKey)
writeFileSync(signaturePath, signature, { mode: 0o600 })
console.log('Signed release manifest with RSA-SHA256.')
