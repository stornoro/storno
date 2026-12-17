#!/usr/bin/env node

import { startServer } from './server.js';
import { loadConfig, saveConfig, getConfigDir } from './config.js';
import { installFileLog } from './utils/file-log.js';
import { discoverCertificates } from './certificates/discovery.js';
import { resolvePkcs11Toolchain } from './utils/toolchain.js';
import { registerProtocol } from './protocol.js';
import { resolve } from 'node:path';
import { runSign, SIGN_USAGE } from './cli/sign.js';
import { startMenuBarAndKeepCurrent } from './integration/menubar.js';

declare const __VERSION__: string;
const VERSION = typeof __VERSION__ !== 'undefined' ? __VERSION__ : 'dev';

/** Resolve how to launch this binary. */
function resolveBinaryCommand(): { isPkg: boolean; execPath: string } {
  // pkg bundles set process.pkg; the real executable is process.execPath
  if ((process as any).pkg) {
    return { isPkg: true, execPath: process.execPath };
  }
  // Running via node — need "node <absolute-script-path>"
  return { isPkg: false, execPath: resolve(process.argv[1]) };
}

async function main() {
  const args = process.argv.slice(2);
  const command = args[0];

  switch (command) {
    case 'start':
      console.log(`Log file: ${installFileLog(getConfigDir())}`);
      try {
        registerProtocol(resolveBinaryCommand());
      } catch {
        // Best-effort — don't block startup
      }
      startServer();
      startMenuBarAndKeepCurrent(resolveBinaryCommand(), VERSION);
      break;

    case 'install': {
      const cmd = resolveBinaryCommand();
      try {
        registerProtocol(cmd);
        console.log('Protocol handler registered successfully.');
        console.log(`  Scheme:  storno-agent://`);
        if (process.platform === 'darwin') console.log('  Finder:  right-click a PDF, Quick Actions, "Semnează cu Storno"');
        console.log(`  Binary:  ${cmd.execPath}`);
      } catch (err) {
        console.error('Failed to register protocol handler:', (err as Error).message);
        process.exit(1);
      }
      break;
    }

    case 'sign':
      process.exitCode = await runSign(args.slice(1));
      break;

    case 'status': {
      const config = loadConfig();
      try {
        const res = await fetch(`https://agent.storno.ro:${config.port}/health`, {
          signal: AbortSignal.timeout(2000),
        });
        const data = await res.json() as Record<string, unknown>;
        console.log('Agent is running');
        console.log(`  Version:  ${data.version}`);
        console.log(`  Platform: ${data.platform}`);
        console.log(`  Port:     ${config.port}`);
      } catch {
        console.log('Agent is not running');
        process.exit(1);
      }
      break;
    }

    case 'certificates': {
      const config = loadConfig();
      const toolchain = resolvePkcs11Toolchain(config);
      if (toolchain) {
        console.log(`PKCS#11 module: ${toolchain.module} (${toolchain.moduleName}, ${toolchain.moduleArchs.join('/')})`);
        if (toolchain.emulated) {
          console.log(`  Module needs ${toolchain.requiredArch} tools (running under emulation)`);
        }
        if (toolchain.missing.length) {
          console.log('  Toolchain incomplete:');
          for (const m of toolchain.missing) console.log(`    - ${m}`);
        } else {
          console.log(`  curl: ${toolchain.curlPath}`);
          console.log(`  openssl: ${toolchain.opensslPath}`);
          console.log(`  pkcs11-tool: ${toolchain.pkcs11ToolPath}`);
        }
        console.log('');
      }
      const certs = discoverCertificates(config);
      if (certs.length === 0) {
        console.log('No certificates found.');
        console.log('');
        console.log('Tips:');
        console.log('  - Make sure your hardware token is plugged in');
        console.log('  - Install the token vendor middleware (PKCS#11 module)');
        console.log('  - If the module is not auto-detected, configure it:');
        console.log('    storno-agent config --pkcs11-module /path/to/module');
        if (process.platform === 'darwin') {
          console.log('  - macOS: tokens without a Keychain driver need Homebrew curl + libp11 + opensc');
        }
      } else {
        console.log(`Found ${certs.length} certificate(s):\n`);
        for (const cert of certs) {
          console.log(`  ID:      ${cert.id}`);
          console.log(`  Subject: ${cert.subject}`);
          console.log(`  Source:  ${cert.source}`);
          console.log(`  Kind:    ${cert.kind}${cert.kind === 'cloud' ? ' (no PIN: the vendor app approves each operation)' : cert.kind === 'software' ? ' (no PIN)' : ' (PIN required)'}`);
          if (cert.provider) console.log(`  Provider: ${cert.provider}`);
          if (cert.issuer) console.log(`  Issuer:  ${cert.issuer}`);
          if (cert.notAfter) console.log(`  Expires: ${cert.notAfter}`);
          console.log('');
        }
      }
      break;
    }

    case 'config': {
      const flag = args[1];
      const value = args[2];

      if (flag === '--pkcs11-module' && value) {
        const config = saveConfig({ pkcs11Module: value });
        console.log(`PKCS#11 module set to: ${config.pkcs11Module}`);
      } else if (flag === '--port' && value) {
        const port = parseInt(value, 10);
        if (isNaN(port) || port < 1024 || port > 65535) {
          console.error('Port must be between 1024 and 65535');
          process.exit(1);
        }
        const config = saveConfig({ port });
        console.log(`Port set to: ${config.port}`);
      } else if (flag === '--timestamp-url' && value) {
        const off = value === 'none' || value === 'off';
        if (!off && !/^https?:\/\/\S+$/.test(value)) {
          console.error('The time-stamping authority must be an http(s) URL, or "none" to switch timestamps off.');
          process.exit(1);
        }
        saveConfig({ timestampUrl: off ? null : value });
        console.log(off ? 'Timestamps: off' : `Timestamps: ${value}`);
      } else if (flag === '--show') {
        const config = loadConfig();
        console.log(JSON.stringify(config, null, 2));
      } else {
        console.log('Usage:');
        console.log('  storno-agent config --pkcs11-module <path>');
        console.log('  storno-agent config --port <number>');
        console.log('  storno-agent config --timestamp-url <url|none>');
        console.log('  storno-agent config --show');
      }
      break;
    }

    case 'help':
    case '--help':
    case '-h':
      console.log('Storno ANAF Agent — Local mTLS proxy for hardware USB tokens\n');
      console.log('Usage:');
      console.log('  storno-agent                Start the agent server (default)');
      console.log('  storno-agent start          Start the agent server');
      console.log('  storno-agent status         Check if the agent is running');
      console.log('  storno-agent install        Register storno-agent:// URL protocol');
      console.log('  storno-agent certificates   List available certificates');
      console.log('  storno-agent sign <files>   Sign local PDF documents with your certificate');
      console.log('  storno-agent config         Manage configuration');
      console.log('');
      console.log('Options:');
      console.log('  storno-agent config --pkcs11-module <path>  Set PKCS#11 module (Linux/macOS, auto-detected when omitted)');
      console.log('  storno-agent config --timestamp-url <url|none>  Time-stamping authority (RFC 3161) for documents signed here');
      console.log('  storno-agent config --port <number>         Set server port');
      console.log('  storno-agent config --show                  Show current config');
      console.log('');
      console.log(SIGN_USAGE);
      break;

    default:
      // No command, URL scheme arg (storno-agent://...), or unknown → start server
      console.log(`Log file: ${installFileLog(getConfigDir())}`);
      try {
        registerProtocol(resolveBinaryCommand());
      } catch {
        // Best-effort
      }
      startServer();
      startMenuBarAndKeepCurrent(resolveBinaryCommand(), VERSION);
      break;
  }
}

main();
