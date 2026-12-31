import { dbQuery } from "./tenants";

/**
 * Sets who has a beta feature straight in the database (src/common/libs/BetaFeatures/BetaFeatures.php). Every other test
 * expects them all hidden, as they are by default, so whatever turns one on calls resetBetas() when it's done.
 */
export function setServer(mode: "hidden" | "all" | "chosen" | "only", beta = "quote-builder") {
  dbQuery("REPLACE INTO betaFeatures (betaFeatures_beta, betaFeatures_mode) VALUES (?, ?)", [beta, mode]);
}

export function setBusiness(instanceId: number, mode: "off" | "offer" | "on" | "only", allowed = false, beta = "quote-builder") {
  dbQuery("REPLACE INTO betaFeaturesInstances (instances_id, betaFeaturesInstances_beta, betaFeaturesInstances_mode, betaFeaturesInstances_allowed) VALUES (?, ?, ?, ?)", [instanceId, beta, mode, allowed ? 1 : 0]);
}

export function resetBetas() {
  for (const table of ["betaFeatures", "betaFeaturesInstances", "betaFeaturesUsers"]) dbQuery(`DELETE FROM ${table}`);
}

/** For the tables of pages and endpoints: turns a beta on for everyone in a business, and back off */
export const withBeta = (beta: string) => ({
  before: (t: { instanceId: number }) => {
    setServer("all", beta);
    setBusiness(t.instanceId, "on", false, beta);
  },
  after: resetBetas,
});
