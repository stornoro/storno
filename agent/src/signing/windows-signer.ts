/**
 * Windows CMS/PKCS#7 signing using .NET CmsSigner via PowerShell.
 *
 * Uses the same CNG SmartCardPin pattern as powershell-proxy.ts.
 */

import { execFile } from 'node:child_process';
import { writeFileSync, readFileSync, unlinkSync, mkdirSync } from 'node:fs';
import { join } from 'node:path';
import { tmpdir } from 'node:os';
import { randomUUID } from 'node:crypto';

export async function signHashWindows(
  data: Buffer,
  certificateId: string,
  pin?: string,
  /** Fail when the key cannot take the PIN from the agent, instead of signing through the middleware's own dialog or cache. */
  pinRequired = false,
): Promise<Buffer> {
  const id = randomUUID();
  const workDir = join(tmpdir(), 'storno-pdfsign');
  mkdirSync(workDir, { recursive: true });

  const dataPath = join(workDir, `${id}_data.bin`);
  const sigPath = join(workDir, `${id}_sig.der`);

  writeFileSync(dataPath, data);

  // PowerShell script that:
  // 1. Loads certificate from Windows store
  // 2. Sets PIN on CNG key (if provided)
  // 3. Creates CMS/PKCS#7 detached signature
  // 4. Writes DER-encoded signature to file
  // The PIN reaches PowerShell through the environment, never as script text: a PIN may hold
  // any character, and text inside a double-quoted PowerShell string is evaluated.
  const pinBlock = pin ? `
# Set the PIN on the CNG key so the middleware shows no dialog (UTF-16LE, null-terminated)
$pin = $env:STORNO_SIGN_PIN
$key = [System.Security.Cryptography.X509Certificates.RSACertificateExtensions]::GetRSAPrivateKey($cert)
if (-not $key) {
    $key = [System.Security.Cryptography.X509Certificates.ECDsaCertificateExtensions]::GetECDsaPrivateKey($cert)
}
$cngKey = $null
if ($key -is [System.Security.Cryptography.RSACng]) { $cngKey = $key.Key }
elseif ($key -is [System.Security.Cryptography.ECDsaCng]) { $cngKey = $key.Key }
if (-not $cngKey) {
    if ($env:STORNO_SIGN_PIN_REQUIRED -eq "1") {
        # A key this code cannot hand the PIN to would sign with whatever the middleware has
        # cached. The caller asked for a signature confirmed by this PIN: stop.
        Write-Error "PIN_NOT_APPLIED: this certificate's key does not accept a PIN from the agent"
        exit 1
    }
} else {
$cngKey.SetProperty(
    (New-Object System.Security.Cryptography.CngProperty(
        "SmartCardPin",
        [System.Text.Encoding]::Unicode.GetBytes($pin + [char]0),
        [System.Security.Cryptography.CngPropertyOptions]::None
    ))
)

# Verify PIN works with a test sign
try {
    $testData = [byte[]]@(1,2,3,4)
    if ($key -is [System.Security.Cryptography.RSACng]) {
        $null = $key.SignData($testData, [System.Security.Cryptography.HashAlgorithmName]::SHA256, [System.Security.Cryptography.RSASignaturePadding]::Pkcs1)
    } else {
        $null = $key.SignData($testData, [System.Security.Cryptography.HashAlgorithmName]::SHA256)
    }
} catch {
    Write-Error "PIN verification failed: $_"
    exit 1
}
}
` : '';

  const script = `
$ErrorActionPreference = "Stop"

# Load certificate
$cert = Get-ChildItem -Path "Cert:\\CurrentUser\\My\\${certificateId}" -ErrorAction Stop

${pinBlock}

# Read data to sign
$dataBytes = [System.IO.File]::ReadAllBytes("${dataPath.replace(/\\/g, '\\\\')}")

# Create ContentInfo (the data being signed)
$contentInfo = New-Object System.Security.Cryptography.Pkcs.ContentInfo(,$dataBytes)

# Create SignedCms for detached signature
$signedCms = New-Object System.Security.Cryptography.Pkcs.SignedCms($contentInfo, $true)

# Create CmsSigner
$cmsSigner = New-Object System.Security.Cryptography.Pkcs.CmsSigner($cert)
$cmsSigner.DigestAlgorithm = New-Object System.Security.Cryptography.Oid("2.16.840.1.101.3.4.2.1") # SHA-256
$cmsSigner.IncludeOption = [System.Security.Cryptography.X509Certificates.X509IncludeOption]::EndCertOnly

# Sign
$signedCms.ComputeSignature($cmsSigner, $false)

# Get DER-encoded CMS signature
$sigBytes = $signedCms.Encode()

# Write to file
[System.IO.File]::WriteAllBytes("${sigPath.replace(/\\/g, '\\\\')}", $sigBytes)

Write-Output "OK"
`;

  try {
    await new Promise<void>((resolve, reject) => {
      // Without a PIN (cloud / software certificate) the vendor's key provider may
      // ask the user to approve the signature: give them time to do so.
      execFile('powershell.exe', [
        '-NoProfile', '-NonInteractive', '-Command', script,
      ], { timeout: pin ? 60_000 : 180_000, env: pin ? { ...process.env, STORNO_SIGN_PIN: pin, STORNO_SIGN_PIN_REQUIRED: pinRequired ? '1' : '0' } : process.env }, (err, stdout, stderr) => {
        if (err) {
          const msg = stderr || stdout || err.message;
          if (msg.includes('PIN verification failed')) {
            reject(new Error('PIN verification failed'));
          } else {
            reject(new Error(`Windows signing failed: ${msg}`));
          }
          return;
        }
        resolve();
      });
    });

    return readFileSync(sigPath);
  } finally {
    try { unlinkSync(dataPath); } catch { /* ignore */ }
    try { unlinkSync(sigPath); } catch { /* ignore */ }
  }
}
