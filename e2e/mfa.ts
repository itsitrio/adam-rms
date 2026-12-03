import crypto from "crypto";

/** Authenticator app codes (RFC 6238), as an app would show them, for a base32 secret from api/account/mfa/totpSetup.php */
export function totp(secret: string, offsetSteps = 0) {
  const alphabet = "ABCDEFGHIJKLMNOPQRSTUVWXYZ234567";
  let bits = "";
  for (const char of secret.replace(/=+$/, "").toUpperCase()) bits += alphabet.indexOf(char).toString(2).padStart(5, "0");
  const key = Buffer.from((bits.match(/.{8}/g) ?? []).map((byte) => parseInt(byte, 2)));
  const step = Math.floor(Date.now() / 1000 / 30) + offsetSteps;
  const counter = Buffer.alloc(8);
  counter.writeBigUInt64BE(BigInt(step));
  const hash = crypto.createHmac("sha1", key).update(counter).digest();
  const offset = hash[19] & 0x0f;
  return String((hash.readUInt32BE(offset) & 0x7fffffff) % 1_000_000).padStart(6, "0");
}

/** A code that isn't any of the ones accepted around now */
export function wrongCode(secret: string) {
  const accepted = new Set([-1, 0, 1].map((offset) => totp(secret, offset)));
  for (let i = 0; ; i++) {
    const code = String(i).padStart(6, "0");
    if (!accepted.has(code)) return code;
  }
}
