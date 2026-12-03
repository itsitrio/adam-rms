import crypto from "crypto";
import type { Page } from "@playwright/test";
import { BASE_URL } from "./env";

/**
 * A software passkey, standing in for a phone or security key: it answers the options AdamRMS gives
 * navigator.credentials.create() and .get() as a real authenticator would (attestation "none").
 * The suite serves AdamRMS from an IP address, which browsers won't make real passkeys for.
 */

export function b64url(data: Buffer | Uint8Array) {
  return Buffer.from(data).toString("base64url");
}

/** Just enough CBOR to write an attestation object and a COSE key */
export function cbor(value: unknown): Buffer {
  const head = (major: number, n: number) => {
    if (n < 24) return Buffer.from([(major << 5) | n]);
    if (n < 0x100) return Buffer.from([(major << 5) | 24, n]);
    if (n < 0x10000) return Buffer.from([(major << 5) | 25, n >> 8, n & 0xff]);
    const b = Buffer.alloc(5);
    b[0] = (major << 5) | 26;
    b.writeUInt32BE(n, 1);
    return b;
  };
  if (typeof value === "number") return value >= 0 ? head(0, value) : head(1, -1 - value);
  if (typeof value === "string") return Buffer.concat([head(3, Buffer.byteLength(value)), Buffer.from(value)]);
  if (Buffer.isBuffer(value)) return Buffer.concat([head(2, value.length), value]);
  if (value instanceof Map) return Buffer.concat([head(5, value.size), ...[...value].flatMap(([k, v]) => [cbor(k), cbor(v)])]);
  throw new Error(`Can't encode ${value}`);
}

type Options = Record<string, any>;

export class SoftwarePasskey {
  readonly credentialId = crypto.randomBytes(32);
  private readonly keys: crypto.KeyPairKeyObjectResult;
  signCount = 0;

  constructor(readonly kind: "ES256" | "RS256" = "ES256", readonly rpId = new URL(BASE_URL).hostname, readonly origin = BASE_URL, signCount = 0) {
    this.keys = kind === "ES256" ? crypto.generateKeyPairSync("ec", { namedCurve: "P-256" }) : crypto.generateKeyPairSync("rsa", { modulusLength: 2048 });
    this.signCount = signCount;
  }

  get id() {
    return b64url(this.credentialId);
  }

  private coseKey() {
    const jwk = this.keys.publicKey.export({ format: "jwk" });
    if (this.kind === "ES256") return new Map<number, unknown>([[1, 2], [3, -7], [-1, 1], [-2, Buffer.from(jwk.x!, "base64url")], [-3, Buffer.from(jwk.y!, "base64url")]]);
    return new Map<number, unknown>([[1, 3], [3, -257], [-1, Buffer.from(jwk.n!, "base64url")], [-2, Buffer.from(jwk.e!, "base64url")]]);
  }

  private authData(attested: boolean, rpId = this.rpId) {
    const counter = Buffer.alloc(4);
    counter.writeUInt32BE(this.signCount);
    const parts: Buffer[] = [crypto.createHash("sha256").update(rpId).digest(), Buffer.from([attested ? 0x45 : 0x05]), counter];
    if (attested) {
      const length = Buffer.alloc(2);
      length.writeUInt16BE(this.credentialId.length);
      parts.push(Buffer.alloc(16), length, this.credentialId, cbor(this.coseKey()));
    }
    return Buffer.concat(parts);
  }

  private clientData(type: string, challenge: string, origin = this.origin) {
    return Buffer.from(JSON.stringify({ type, challenge, origin, crossOrigin: false }));
  }

  /** The parts of the response to navigator.credentials.create(). `tamper` breaks one part. */
  createParts(options: Options, tamper: { challenge?: string; origin?: string; rpId?: string } = {}) {
    const clientDataJSON = this.clientData("webauthn.create", tamper.challenge ?? options.challenge, tamper.origin);
    const attestationObject = cbor(new Map<string, unknown>([["fmt", "none"], ["attStmt", new Map()], ["authData", this.authData(true, tamper.rpId)]]));
    return { id: this.id, clientDataJSON: b64url(clientDataJSON), attestationObject: b64url(attestationObject) };
  }

  /** The response to navigator.credentials.create(), as AdamRMS's pages post it (PublicKeyCredential.toJSON()) */
  create(options: Options, tamper: { challenge?: string; origin?: string; rpId?: string } = {}) {
    const { id, ...response } = this.createParts(options, tamper);
    return { credential: JSON.stringify({ id, rawId: id, type: "public-key", response }) };
  }

  /** The response to navigator.credentials.get(), as AdamRMS's pages post it. `signWith` signs with another passkey's key instead. */
  get(options: Options, settings: { signWith?: SoftwarePasskey; bumpCounter?: boolean } = {}) {
    const { id, ...response } = this.getParts(options, settings);
    return { credential: JSON.stringify({ id, rawId: id, type: "public-key", response }) };
  }

  getParts(options: Options, { signWith, bumpCounter = true }: { signWith?: SoftwarePasskey; bumpCounter?: boolean } = {}) {
    if (bumpCounter && this.signCount > 0) this.signCount++;
    const clientDataJSON = this.clientData("webauthn.get", options.challenge);
    const authenticatorData = this.authData(false);
    const signed = Buffer.concat([authenticatorData, crypto.createHash("sha256").update(clientDataJSON).digest()]);
    const signature = crypto.sign("sha256", new Uint8Array(signed), (signWith ?? this).keys.privateKey);
    return { id: this.id, clientDataJSON: b64url(clientDataJSON), authenticatorData: b64url(authenticatorData), signature: b64url(signature) };
  }
}

/** Replaces navigator.credentials in the page with `passkey`, as if the user had one on their device */
export async function usePasskeyInBrowser(page: Page, passkey: SoftwarePasskey) {
  await page.exposeFunction("e2ePasskey", (kind: "create" | "get", options: Options) => (kind === "create" ? passkey.createParts(options) : passkey.getParts(options)));
  await page.addInitScript(() => {
    const toB64url = (buffer: ArrayBuffer | ArrayBufferView) => {
      const bytes = buffer instanceof ArrayBuffer ? new Uint8Array(buffer) : new Uint8Array(buffer.buffer, buffer.byteOffset, buffer.byteLength);
      return btoa(String.fromCharCode(...bytes)).replace(/\+/g, "-").replace(/\//g, "_").replace(/=+$/, "");
    };
    const toBuffer = (value: string) => Uint8Array.from(atob(value.replace(/-/g, "+").replace(/_/g, "/")), (c) => c.charCodeAt(0)).buffer;
    const call = (window as any).e2ePasskey;
    (window as any).PublicKeyCredential = (window as any).PublicKeyCredential ?? function () {};
    Object.defineProperty(navigator, "credentials", {
      value: {
        create: async ({ publicKey }: any) => {
          const response = await call("create", { challenge: toB64url(publicKey.challenge) });
          return { rawId: toBuffer(response.id), type: "public-key", response: { clientDataJSON: toBuffer(response.clientDataJSON), attestationObject: toBuffer(response.attestationObject) } };
        },
        get: async ({ publicKey }: any) => {
          const response = await call("get", { challenge: toB64url(publicKey.challenge) });
          return { rawId: toBuffer(response.id), response: { clientDataJSON: toBuffer(response.clientDataJSON), authenticatorData: toBuffer(response.authenticatorData), signature: toBuffer(response.signature) } };
        },
      },
    });
  });
}
