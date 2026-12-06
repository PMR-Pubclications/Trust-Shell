import crypto from "node:crypto";

export const LOGIN_GENERATOR_URL =
  "https://github.com/PMR-Pubclications/Trust-Main/blob/main/asset%2Fjs%2Fsecurity%2Flogin_api_string_generator.js";

export const BTC_MINING_OPTOUT_ANNUAL_FEE_USD = 200.0;

const DEFAULT_MAX_AGE_MS = 60_000;

export function toRawGitHubUrl(blobUrl = LOGIN_GENERATOR_URL) {
  return blobUrl
    .replace(/^https:\/\/github\.com\//, "https://raw.githubusercontent.com/")
    .replace("/blob/", "/");
}

function encryptPayload(plainText, encryptionKey) {
  const key =
    Buffer.isBuffer(encryptionKey) && encryptionKey.length === 32
      ? encryptionKey
      : crypto.createHash("sha256").update(String(encryptionKey)).digest();

  const iv = crypto.randomBytes(12);
  const cipher = crypto.createCipheriv("aes-256-gcm", key, iv);
  const ciphertext = Buffer.concat([cipher.update(plainText, "utf8"), cipher.final()]);
  const authTag = cipher.getAuthTag();

  return {
    iv: iv.toString("base64url"),
    tag: authTag.toString("base64url"),
    ciphertext: ciphertext.toString("base64url"),
  };
}

function decryptPayload(encryptedObj, encryptionKey) {
  const key =
    Buffer.isBuffer(encryptionKey) && encryptionKey.length === 32
      ? encryptionKey
      : crypto.createHash("sha256").update(String(encryptionKey)).digest();

  const iv = Buffer.from(encryptedObj.iv, "base64url");
  const authTag = Buffer.from(encryptedObj.tag, "base64url");
  const ciphertext = Buffer.from(encryptedObj.ciphertext, "base64url");

  const decipher = crypto.createDecipheriv("aes-256-gcm", key, iv);
  decipher.setAuthTag(authTag);

  return Buffer.concat([decipher.update(ciphertext), decipher.final()]).toString("utf8");
}

function isAdminCaller(callerRole) {
  return callerRole === "admin" || callerRole === "administrator";
}

export function resolveTrustShellPreferences(storedRecord, loginInput, callerRole = "user") {
  const facialOptIn = Boolean(storedRecord?.facialOptIn && loginInput?.facialOptIn);
  const facialRef = facialOptIn ? loginInput?.facialRef ?? storedRecord?.facialRef ?? null : null;

  const optedOutOfBtcMining = Boolean(
    storedRecord?.btcMiningOptOutSubscribed ?? storedRecord?.btcMiningOptOut ?? false
  );

  const adminVisibleSubscription = isAdminCaller(callerRole)
    ? {
        visibility: "admin_only",
        optedIn: optedOutOfBtcMining,
        annualFeeUsd: BTC_MINING_OPTOUT_ANNUAL_FEE_USD,
        billingCycle: "annual",
        miningDisabled: optedOutOfBtcMining,
      }
    : null;

  return {
    facialOptIn,
    facialRef,
    miningDisabled: optedOutOfBtcMining,
    adminVisibleSubscription,
  };
}

export function buildCanonicalLoginPayload({
  accountId,
  nfcCardId,
  fingerprintRef,
  voiceRef,
  facialOptIn = false,
  facialRef = null,
  btcMiningOptOutSubscription = null,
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
    version: 3,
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
    trustShellState: {
      btcMiningDisabled: Boolean(btcMiningOptOutSubscription?.miningDisabled),
      btcMiningOptOutSubscription: btcMiningOptOutSubscription ?? null,
    },
  };

  return {
    payload,
    canonicalJson: JSON.stringify(payload),
  };
}

export function signAndEncodeLoginPayload(canonicalJson, signingSecret, encryptionKey = null) {
  const dataField = encryptionKey
    ? encryptPayload(canonicalJson, encryptionKey)
    : Buffer.from(canonicalJson, "utf8").toString("base64");

  const signingInput = typeof dataField === "string" ? dataField : JSON.stringify(dataField);

  const signature = crypto
    .createHmac("sha256", signingSecret)
    .update(signingInput, "utf8")
    .digest("base64url");

  const envelope = {
    alg: "HS256",
    enc: encryptionKey ? "A256GCM" : "NONE",
    generatorUrl: LOGIN_GENERATOR_URL,
    data: dataField,
    sig: signature,
  };

  return {
    apiLoginString: Buffer.from(JSON.stringify(envelope), "utf8").toString("base64"),
    signature,
  };
}

export async function loginWithTrustMainGenerator({
  loginInput,
  trustShellStore,
  signingSecret,
  encryptionKey = null,
  apiEndpoint = null,
  generatorUrl = LOGIN_GENERATOR_URL,
  callerRole = "user",
  seenNonces = null,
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

  const prefs = resolveTrustShellPreferences(stored, loginInput, callerRole);

  if (prefs.facialOptIn && stored.facialRef && stored.facialRef !== prefs.facialRef) {
    throw new Error("Facial recognition mismatch against Trust-Shell.");
  }

  const nonce = loginInput.nonce ?? crypto.randomBytes(16).toString("hex");
  if (seenNonces && seenNonces.has(nonce)) {
    throw new Error("Replay detected: nonce has already been used.");
  }

  const { payload, canonicalJson } = buildCanonicalLoginPayload({
    accountId: loginInput.accountId,
    nfcCardId: loginInput.nfcCardId,
    fingerprintRef: loginInput.fingerprintRef,
    voiceRef: loginInput.voiceRef,
    facialOptIn: prefs.facialOptIn,
    facialRef: prefs.facialRef,
    btcMiningOptOutSubscription: prefs.adminVisibleSubscription
      ? {
          ...prefs.adminVisibleSubscription,
          storedIn: "Trust-Shell",
        }
      : {
          visibility: "admin_only",
          storedIn: "Trust-Shell",
          miningDisabled: prefs.miningDisabled,
        },
    generatorUrl,
    issuedAt: loginInput.issuedAt ?? new Date().toISOString(),
    nonce,
  });

  if (seenNonces) {
    seenNonces.add(nonce);
  }

  if (apiEndpoint && typeof fetchFn === "function") {
    const res = await fetchFn(apiEndpoint, {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({
        generatorUrl,
        rawGeneratorUrl: toRawGitHubUrl(generatorUrl),
        callerRole,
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
      rawGeneratorUrl: toRawGitHubUrl(generatorUrl),
      apiLoginString: remoteData.apiLoginString,
      payload,
    };
  }

  if (!signingSecret) {
    throw new Error("signingSecret is required when calling local signing fallback.");
  }

  const { apiLoginString, signature } = signAndEncodeLoginPayload(
    canonicalJson,
    signingSecret,
    encryptionKey
  );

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

export function verifyLoginString({
  apiLoginString,
  signingSecret,
  encryptionKey = null,
  callerRole = "user",
  maxAgeMs = DEFAULT_MAX_AGE_MS,
  nowMs = Date.now(),
}) {
  const decoded = JSON.parse(Buffer.from(apiLoginString, "base64").toString("utf8"));
  if (!decoded || decoded.alg !== "HS256" || !decoded.data || !decoded.sig) {
    return { valid: false, reason: "malformed_envelope", payload: null };
  }

  const signingInput =
    typeof decoded.data === "string" ? decoded.data : JSON.stringify(decoded.data);

  const expectedSig = crypto
    .createHmac("sha256", signingSecret)
    .update(signingInput, "utf8")
    .digest("base64url");

  const actualBuf = Buffer.from(decoded.sig, "utf8");
  const expectedBuf = Buffer.from(expectedSig, "utf8");

  if (
    actualBuf.length !== expectedBuf.length ||
    !crypto.timingSafeEqual(actualBuf, expectedBuf)
  ) {
    return { valid: false, reason: "invalid_signature", payload: null };
  }

  const canonicalJson =
    decoded.enc === "A256GCM"
      ? decryptPayload(decoded.data, encryptionKey)
      : Buffer.from(decoded.data, "base64").toString("utf8");

  const payload = JSON.parse(canonicalJson);
  const issuedMs = Date.parse(payload.issuedAt);

  if (Number.isNaN(issuedMs) || nowMs - issuedMs > maxAgeMs) {
    return { valid: false, reason: "expired_login_string", payload: null };
  }

  if (!isAdminCaller(callerRole) && payload.trustShellState?.btcMiningOptOutSubscription) {
    const sub = payload.trustShellState.btcMiningOptOutSubscription;
    payload.trustShellState.btcMiningOptOutSubscription = {
      visibility: "admin_only",
      storedIn: sub.storedIn ?? "Trust-Shell",
      miningDisabled: Boolean(sub.miningDisabled),
    };
  }

  return { valid: true, reason: "ok", payload };
}
