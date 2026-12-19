/**
 * The GitHub repository this website documents, for its GitHub, issue, release, Docker image and edit links.
 * It is set when the site is built: ADAMRMS_REPOSITORY ("owner/name") if given, then GitHub Actions' GITHUB_REPOSITORY,
 * and otherwise the repository the docs are written for. The Markdown pages name that one, and remarkRepository swaps it.
 */
export const DEFAULT_REPOSITORY = "itsitrio/adam-rms";

function configuredRepository(): string {
  for (const value of [process.env.ADAMRMS_REPOSITORY, process.env.GITHUB_REPOSITORY]) {
    const repository = value?.trim();
    if (repository && /^[A-Za-z0-9-]+\/[A-Za-z0-9._-]+$/.test(repository)) return repository;
  }
  return DEFAULT_REPOSITORY;
}

export const repository = configuredRepository();
export const repositoryUrl = `https://github.com/${repository}`;

/** Text naming the default repository, rewritten to name the one being built: Docker image names must be lowercase */
export function rewriteRepository(text: string): string {
  if (repository === DEFAULT_REPOSITORY) return text;
  const defaultName = DEFAULT_REPOSITORY.split("/")[1];
  const image = repository.toLowerCase();
  return text
    .replaceAll(`${DEFAULT_REPOSITORY}/pkgs/container/${defaultName}`, `${repository}/pkgs/container/${image.split("/")[1]}`)
    .replaceAll(`ghcr.io/${DEFAULT_REPOSITORY}`, `ghcr.io/${image}`)
    .replaceAll(DEFAULT_REPOSITORY, repository);
}

type MarkdownNode = { type: string; value?: unknown; url?: unknown; children?: MarkdownNode[] };

/** Remark plugin: rewrites the repository named in a page's text, code and link addresses */
export function remarkRepository() {
  const visit = (node: MarkdownNode) => {
    if (["text", "inlineCode", "code", "html"].includes(node.type) && typeof node.value === "string") node.value = rewriteRepository(node.value);
    if (typeof node.url === "string") node.url = rewriteRepository(node.url);
    node.children?.forEach(visit);
  };
  return (tree: MarkdownNode) => visit(tree);
}
