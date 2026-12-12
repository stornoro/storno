/**
 * Sign a declaration PDF with the taxpayer's certificate and upload it to the
 * ANAF declarations portal. Shared by the /sign-and-submit HTTP route and the
 * unattended declaration queue of the SPV monitor.
 */

import type { AgentConfig } from '../config.js';
import { curlProxy, type ProxyResponse } from '../proxy/curl-proxy.js';
import { signPdf } from './pdf-signer.js';

/** Allowed proxy target hosts. */
export const ALLOWED_HOSTS = ['webserviced.anaf.ro', 'epatrim.anaf.ro', 'api.anaf.ro', 'decl.anaf.mfinante.gov.ro', 'www.anaf.ro', 'login.anaf.ro'];

export interface SubmitDeclarationInput {
  /** Unsigned PDF. */
  pdf: Buffer;
  certificateId: string;
  pin?: string;
  uploadUrl: string;
  uploadHeaders?: Record<string, string>;
  uploadContentType?: string;
  /** 'multipart' = e-guvernare declarations portal (file field + APM session), default raw body. */
  uploadMode?: 'raw' | 'multipart';
  uploadField?: string;
  fileName?: string;
  sessionUrl?: string;
}

/** Throws when the upload URL is not an ANAF host the agent may talk to. */
export function assertAllowedUploadUrl(uploadUrl: string): void {
  let host: string;
  try {
    host = new URL(uploadUrl).hostname;
  } catch {
    throw new Error('Invalid uploadUrl');
  }
  if (!ALLOWED_HOSTS.includes(host)) throw new Error(`Host not allowed: ${host}`);
}

export async function submitSignedDeclaration(input: SubmitDeclarationInput, config: AgentConfig): Promise<ProxyResponse> {
  assertAllowedUploadUrl(input.uploadUrl);

  // Step 1: sign the PDF
  console.log(`[sign-and-submit] Signing PDF for cert ${input.certificateId.substring(0, 8)}...`);
  const signedPdf = await signPdf(input.pdf, input.certificateId, input.pin, config);
  console.log(`[sign-and-submit] PDF signed (${signedPdf.length} bytes)`);

  // Step 2: upload the signed PDF to ANAF over mTLS
  console.log(`[sign-and-submit] Uploading to ${input.uploadUrl}`);
  let uploadResult: ProxyResponse;
  if (input.uploadMode === 'multipart') {
    // e-guvernare declarations portal: the F5 APM in front of it needs the
    // certificate handshake on the entry page first (sets MRHSession/F5_ST/
    // JSESSIONID in the cookie jar), then the multipart POST rides that session.
    // Login choreography (verified live): GET the app → APM login page with the
    // "vhost=standard" form → POST it (curl follows the redirects, the certificate is
    // presented on the TLS handshake) → the app page with the upload form appears.
    const browser = { 'User-Agent': 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10.15; rv:154.0) Gecko/20100101 Firefox/154.0', 'Accept': 'text/html,application/xhtml+xml' };
    if (input.sessionUrl) {
      const origin = new URL(input.sessionUrl).origin;
      const auth = { certificateId: input.certificateId, pin: input.pin, web: true as const };
      let page = await curlProxy({ url: input.sessionUrl, method: 'GET', headers: browser, body: '', ...auth }, config);
      if (page.body.includes('vhost')) {
        page = await curlProxy({ url: `${origin}/my.policy`, method: 'POST', headers: { ...browser, 'Content-Type': 'application/x-www-form-urlencoded', Referer: `${origin}/my.policy` }, body: 'vhost=standard', ...auth }, config);
      }
      if (!page.body.includes(input.uploadField || 'linkdoc')) {
        page = await curlProxy({ url: input.sessionUrl, method: 'GET', headers: browser, body: '', ...auth }, config);
      }
      console.log(`[sign-and-submit] portal session: HTTP ${page.statusCode}, upload form ${page.body.includes(input.uploadField || 'linkdoc') ? 'present' : 'MISSING'}`);
      if (!page.body.includes(input.uploadField || 'linkdoc')) {
        throw new Error('ANAF portal did not show the upload form after the certificate login');
      }
    }
    uploadResult = await curlProxy({
      url: input.uploadUrl,
      method: 'POST',
      headers: { ...browser, ...(input.uploadHeaders ?? {}), Referer: input.sessionUrl || input.uploadUrl },
      body: '',
      multipart: {
        field: input.uploadField || 'linkdoc',
        fileName: input.fileName || 'declaratie.pdf',
        contentBase64: signedPdf.toString('base64'),
        contentType: 'application/pdf',
      },
      certificateId: input.certificateId,
      pin: input.pin,
      web: true,
    }, config);
  } else {
    uploadResult = await curlProxy({
      url: input.uploadUrl,
      method: 'POST',
      headers: {
        ...input.uploadHeaders,
        'Content-Type': input.uploadContentType || 'application/pdf',
      },
      body: signedPdf.toString('base64'),
      certificateId: input.certificateId,
      pin: input.pin,
    }, config);
  }

  console.log(`[sign-and-submit] ANAF response: ${uploadResult.statusCode}`);
  return uploadResult;
}
