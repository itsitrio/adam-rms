import { themes as prismThemes } from "prism-react-renderer";
import type { Config } from "@docusaurus/types";
import type * as Preset from "@docusaurus/preset-classic";
import fs from "node:fs";
import { remarkRepository, repository, repositoryUrl } from "./repository";

const production = process.env.CONTEXT === "production"; // Cloudflare Workers set environment variable "CONTEXT" to "production"/"deploy-preview"
const apiSpecExists = fs.existsSync("./static/apiDocs.yaml");

// Ensure api-docs directory exists for the content-docs plugin
if (!fs.existsSync("./api-docs")) {
  fs.mkdirSync("./api-docs", { recursive: true });
}

const config: Config = {
  title: "AnthroRMS",
  headTags: [
    {
      tagName: "link",
      attributes: {
        rel: "icon",
        href: "/img/logoicon.svg",
        type: "image/svg+xml",
      },
    },
    {
      tagName: "link",
      attributes: {
        rel: "apple-touch-icon",
        href: "/img/apple-touch-icon.png",
      },
    },
    {
      tagName: "link",
      attributes: { rel: "manifest", href: "/site.webmanifest" },
    },
    {
      tagName: "script",
      attributes: { type: "application/ld+json" },
      innerHTML: JSON.stringify({
        "@context": "https://schema.org",
        "@graph": [
          {
            "@type": "Organization",
            "@id": "https://open-source.adam-rms.com/#organization",
            name: "AnthroRMS",
            url: "https://open-source.adam-rms.com",
            logo: "https://open-source.adam-rms.com/img/logosmall.png",
            sameAs: [repositoryUrl],
          },
          {
            "@type": "SoftwareApplication",
            name: "AnthroRMS",
            url: "https://open-source.adam-rms.com",
            applicationCategory: "BusinessApplication",
            operatingSystem: "Web",
            license: "https://www.gnu.org/licenses/agpl-3.0.html",
            publisher: { "@id": "https://open-source.adam-rms.com/#organization" },
          },
        ],
      }),
    },
  ],
  tagline:
    "AnthroRMS is a free, open source advanced Rental Management System for Theatre, AV & Broadcast",
  url: "https://open-source.adam-rms.com",
  baseUrl: "/",
  onBrokenLinks: "warn",
  noIndex: !production,
  favicon: "favicon.ico",
  markdown: {
    hooks: {
      onBrokenMarkdownLinks: "warn",
    },
  },
  organizationName: repository.split("/")[0],
  projectName: repository.split("/")[1],
  customFields: { repositoryUrl },
  plugins: [
    "@docusaurus/plugin-ideal-image",
    "docusaurus-plugin-sass",
    [
      "docusaurus-plugin-llms",
      {
        docsDir: [
          { path: "docs", routeBasePath: "docs/v1", label: "Documentation" },
        ],
        includeOrder: [
          "docs/user-guide/**",
          "docs/hosting/**",
          "docs/contributor/**",
        ],
        rootContent:
          "AnthroRMS is a free, open source (AGPLv3), self-hosted rental management system for theatre, AV and broadcast, maintained by its community. It is based on AdamRMS by Bithell Studios Ltd. The REST API is described by the OpenAPI spec at https://open-source.adam-rms.com/apiDocs.yaml. Every page below is available as Markdown, and https://open-source.adam-rms.com/llms-full.txt has them all in one file.",
        generateMarkdownFiles: true,
        excludeImports: true,
        removeDuplicateHeadings: true,
      },
    ],
    ...(apiSpecExists
      ? [
          [
            "docusaurus-plugin-openapi-docs",
            {
              id: "openapi",
              docsPluginId: "api",
              config: {
                api: {
                  specPath: "./static/apiDocs.yaml",
                  outputDir: "api-docs",
                  sidebarOptions: {
                    groupPathsBy: "tag",
                  },
                },
              },
            },
          ],
        ]
      : []),
    [
      "@docusaurus/plugin-content-docs",
      {
        id: "api",
        path: "api-docs",
        routeBasePath: "api",
        sidebarPath: "./api-sidebars.ts",
        docItemComponent: "@theme/ApiItem",
      },
    ],
  ],
  themes: ["docusaurus-theme-openapi-docs"],
  themeConfig: {
    navbar: {
      title: "AnthroRMS",
      logo: {
        alt: "The AnthroRMS logo",
        src: "img/logoicon.svg",
        srcDark: "img/logoicon-white.svg",
      },
      items: [
        {
          type: "doc",
          docId: "user-guide/intro",
          position: "left",
          label: "User Guide",
        },
        {
          label: "Support",
          to: "/support",
        },
        {
          type: "doc",
          docId: "hosting/intro",
          position: "left",
          label: "Self Hosting",
        },
        {
          type: "doc",
          docId: "contributor/intro",
          position: "left",
          label: "Contributing",
        },
        {
          href: "/api/anthrorms-api",
          label: "API Documentation",
        },
        {
          href: repositoryUrl,
          label: "GitHub",
          position: "right",
        },
      ],
    },
    footer: {
      style: "dark",
      copyright: `Copyright © 2018–2026 Bithell Studios Ltd; © 2026${new Date().getFullYear() > 2026 ? `–${new Date().getFullYear()}` : ""} Itrio and contributors. Licensed under the <a href="${repositoryUrl}/blob/main/LICENSE">GNU AGPLv3</a>. AnthroRMS is based on <a href="https://github.com/adam-rms/adam-rms">AdamRMS</a>. <a href="/legal">Legal</a>`,
    },
    metadata: [{ name: "theme-color", content: "#f77e9d" }],
    prism: {
      theme: prismThemes.github,
      darkTheme: prismThemes.dracula,
    },
    image: "img/banner.jpg",
    ...(!production && {
      announcementBar: {
        id: "dev_build",
        content:
          'This is a draft version of our website, to view the current version please visit <a href="https://open-source.adam-rms.com/">open-source.adam-rms.com</a>',
        backgroundColor: "#fafbfc",
        textColor: "#091E42",
        isCloseable: false,
      },
    }),
    colorMode: {
      defaultMode: "light",
      disableSwitch: false,
      respectPrefersColorScheme: true,
    },
    ...(process.env.AGOLIA_API_KEY &&
      process.env.AGOLIA_INDEX &&
      process.env.AGOLIA_APP_ID && {
        algolia: {
          appId: process.env.AGOLIA_APP_ID,
          apiKey: process.env.AGOLIA_API_KEY,
          indexName: process.env.AGOLIA_INDEX,
          contextualSearch: true,
          searchParameters: {},
          disableUserPersonalization: true,
        },
      }),
  } satisfies Preset.ThemeConfig,
  presets: [
    [
      "@docusaurus/preset-classic",
      {
        docs: {
          sidebarPath: "./sidebars.ts",
          editUrl: `${repositoryUrl}/edit/main/website/`,
          remarkPlugins: [remarkRepository],
          editCurrentVersion: true,
          showLastUpdateTime: true,
          showLastUpdateAuthor: true,
          versions: {
            current: {
              label: "v1",
              path: "v1",
            },
          },
        },
        blog: false,
        pages: {
          remarkPlugins: [remarkRepository],
        },
        theme: {
          customCss: "./src/css/custom.css",
        },
      } satisfies Preset.Options,
    ],
  ],
};

export default config;
