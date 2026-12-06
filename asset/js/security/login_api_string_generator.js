import crypto from "node:crypto";

export const LOGIN_GENERATOR_URL =
  "https://github.com/PMR-Pubclications/Trust-Main/blob/main/asset%2Fjs%2Fsecurity%2Flogin_api_string_generator.js";

/**
 * Converts a GitHub blob URL into its raw file URL when needed.
 */
export function toRawGitHubUrl(blobUrl) {
  return blobUrl
    .replace(/^https:\/\/github\.com\//, "https://raw.githubusercontent.com/")
    .replace("/blob/", "/");
}

function buildCanonicalPayload({
  accountId,
  nfcCardId,
  fingerprintRef,
  voiceRef,
  facialOptIn = false,
  facialRef = null,
  generatorUrl = LOGIN_GENERATOR_URL,
  issuedAt = new Date().toISOString(),
  nonce = crypto.randomBytes(16).toString("hex"),
}) {
  if (!accountId || !nfcCardId || !fingerprintRef || !voiceRef) {
    throw new Error("accountId, nfcCardId, fingerprintRef, and voiceRef are required.");
  }
  if (facialOptIn && !facialRef) {
    throw new Error("facialRef is required when facialOptIn is true.");
  }

  const payload = {
    version: 2,
    generatorUrl,
    accountId,
    nonce,
    issuedAt,
    factors: {
      nfc: { tapped: true, cardId: nfcCardId },
      fingerprint: { verified: true, ref: fingerprintRef },
      voice: { verified: true, ref: voiceRef },
      facialRecognition: {
        optedIn: Boolean(facialOptIn),
        verified: Boolean(facialOptIn && facialRef),
        ref: facialOptIn ? facialRef : null,
      },
    },
  };

  const canonicalJson = JSON.stringify(payload);
  return { payload, canonicalJson };
}

function signAndEncodeBase64(canonicalJson, signingSecret) {
  const base64Payload = Buffer.from(canonicalJson, "utf8").toString("base64");
  const signature = crypto
    .createHmac("sha256", signingSecret)
    .update(canonicalJson, "utf8")
    .digest("base64url");

  const envelope = {
    alg: "HS256",
    generatorUrl: LOGIN_GENERATOR_URL,
    data: base64Payload,
    sig: signature,
  };

  return {
    apiLoginString: Buffer.from(JSON.stringify(envelope), "utf8").toString("base64"),
    signature,
  };
}

/**
 * Login execution function that embeds LOGIN_GENERATOR_URL directly in the flow,
 * validates against Trust-Shell, and talks to Trust-Main's API (with local fallback).
 */
export async function loginWithTrustMainGenerator({
  loginInput,
  trustShellStore,
  signingSecret,
  apiEndpoint = null,
  generatorUrl = LOGIN_GENERATOR_URL,
  fetchFn = globalThis.fetch,
}) {
  if (!trustShellStore || typeof trustShellStore.getAccountRecord !== "function") {
    throw new Error("trustShellStore with getAccountRecord is required.");
  }

  const stored = trustShellStore.getAccountRecord(loginInput.accountId);
  if (!stored) {
    throw new Error("Account not found in Trust-Shell.");
  }
  if (stored.nfcCardId !== loginInput.nfcCardId) {
    throw new Error("NFC card mismatch against Trust-Shell.");
  }
  if (stored.fingerprintRef !== loginInput.fingerprintRef) {
    throw new Error("Fingerprint mismatch against Trust-Shell.");
  }
  if (stored.voiceRef !== loginInput.voiceRef) {
    throw new Error("Voice mismatch against Trust-Shell.");
  }

  const effectiveFacialOptIn = Boolean(stored.facialOptIn && loginInput.facialOptIn);
  if (effectiveFacialOptIn && stored.facialRef !== loginInput.facialRef) {
    throw new Error("Facial recognition mismatch against Trust-Shell.");
  }

  const { payload, canonicalJson } = buildCanonicalPayload({
    accountId: loginInput.accountId,
    nfcCardId: loginInput.nfcCardId,
    fingerprintRef: loginInput.fingerprintRef,
    voiceRef: loginInput.voiceRef,
    facialOptIn: effectiveFacialOptIn,
    facialRef: effectiveFacialOptIn ? loginInput.facialRef : null,
    generatorUrl,
  });

  // If a live Trust-Main API endpoint is provided, send the login request directly to it
  // while carrying the generatorUrl reference.
  if (apiEndpoint && typeof fetchFn === "function") {
    const res = await fetchFn(apiEndpoint, {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({
        generatorUrl,
        rawGeneratorUrl: toRawGitHubUrl(generatorUrl),
        payload,
      }),
    });

    if (!res.ok) {
      throw new Error(`Trust-Main generator API responded with status ${res.status}`);
    }

    const remoteData = await res.json();
    return {
      authenticated: true,
      source: "remote_api",
      generatorUrl,
      apiLoginString: remoteData.apiLoginString,
      payload,
    };
  }

  if (!signingSecret) {
    throw new Error("signingSecret is required when calling local signing fallback.");
  }

  const { apiLoginString, signature } = signAndEncodeBase64(canonicalJson, signingSecret);

  return {
    authenticated: true,
    source: "local_generator",
    generatorUrl,
    rawGeneratorUrl: toRawGitHubUrl(generatorUrl),
    apiLoginString,
    signature,
    payload,
  };
}
