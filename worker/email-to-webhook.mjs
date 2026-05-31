const DEFAULT_MAX_RAW_BYTES = 10 * 1024 * 1024;

export default {
  async email(message, env) {
    if (!env.WEBHOOK_URL) {
      message.setReject("Email webhook is not configured");
      return;
    }

    const maxRawBytes = Number(env.MAX_RAW_BYTES || DEFAULT_MAX_RAW_BYTES);
    if (!Number.isFinite(maxRawBytes) || maxRawBytes <= 0) {
      message.setReject("Invalid MAX_RAW_BYTES configuration");
      return;
    }

    if (message.rawSize > maxRawBytes) {
      message.setReject(`Message exceeds ${maxRawBytes} bytes`);
      return;
    }

    const rawBytes = new Uint8Array(await new Response(message.raw).arrayBuffer());
    const payload = {
      schema_version: "yamails.email.inbound.v1",
      received_at: new Date().toISOString(),
      envelope: {
        from: message.from,
        to: message.to,
      },
      headers: collectHeaders(message.headers),
      raw_size: message.rawSize,
      raw_base64: base64Encode(rawBytes),
    };

    const body = JSON.stringify(payload);
    const timestamp = Math.floor(Date.now() / 1000).toString();
    const headers = {
      "content-type": "application/json",
      "user-agent": "yamails-email-worker/1.0",
      "x-mail-webhook-timestamp": timestamp,
    };

    if (env.WEBHOOK_SECRET) {
      headers["x-mail-webhook-signature"] = "sha256=" + await hmacHex(env.WEBHOOK_SECRET, `${timestamp}.${body}`);
    }

    const response = await fetch(env.WEBHOOK_URL, {
      method: "POST",
      headers,
      body,
    });

    if (!response.ok) {
      if (env.FORWARD_TO_ON_FAILURE) {
        await message.forward(env.FORWARD_TO_ON_FAILURE);
        return;
      }
      if (env.REJECT_ON_WEBHOOK_FAILURE === "1") {
        message.setReject(`Webhook returned HTTP ${response.status}`);
        return;
      }
      throw new Error(`Webhook returned HTTP ${response.status}`);
    }

    if (env.FORWARD_TO_ON_SUCCESS) {
      await message.forward(env.FORWARD_TO_ON_SUCCESS);
    }
  },
};

function collectHeaders(headers) {
  const selected = {};
  const wanted = new Set([
    "date",
    "from",
    "to",
    "cc",
    "reply-to",
    "subject",
    "message-id",
    "in-reply-to",
    "references",
    "content-type",
    "dkim-signature",
    "authentication-results",
  ]);

  for (const [name, value] of headers) {
    const lower = name.toLowerCase();
    if (wanted.has(lower)) {
      selected[lower] = value;
    }
  }

  return selected;
}

function base64Encode(bytes) {
  let binary = "";
  const chunkSize = 0x8000;
  for (let offset = 0; offset < bytes.length; offset += chunkSize) {
    const chunk = bytes.subarray(offset, offset + chunkSize);
    binary += String.fromCharCode(...chunk);
  }
  return btoa(binary);
}

async function hmacHex(secret, value) {
  const encoder = new TextEncoder();
  const key = await crypto.subtle.importKey(
    "raw",
    encoder.encode(secret),
    { name: "HMAC", hash: "SHA-256" },
    false,
    ["sign"],
  );
  const signature = await crypto.subtle.sign("HMAC", key, encoder.encode(value));
  return [...new Uint8Array(signature)].map((byte) => byte.toString(16).padStart(2, "0")).join("");
}
