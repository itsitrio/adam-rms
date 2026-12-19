import React from "react";
import clsx from "clsx";
import Layout from "@theme/Layout";
import Link from "@docusaurus/Link";
import useDocusaurusContext from "@docusaurus/useDocusaurusContext";
import styles from "./index.module.css";
import HomepageFeatures from "../components/HomepageFeatures";

function CreditNotice(): React.JSX.Element {
  return (
    <div className={styles.creditNotice} role="note">
      AnthroRMS is based on{" "}
      <Link href="https://github.com/adam-rms/adam-rms">AdamRMS</Link>, created
      by Bithell Studios Ltd.
    </div>
  );
}

function HomepageHeader(): React.JSX.Element {
  const {siteConfig} = useDocusaurusContext();
  const repositoryUrl = siteConfig.customFields?.repositoryUrl as string;
  return (
    <header className={clsx("hero hero--primary", styles.heroBanner)}>
      <div className="container">
        <h1 className="hero__title">{siteConfig.title}</h1>
        <p className="hero__subtitle">
          A free, open source rental management system for theatre, AV and
          broadcast, which you run on your own server. Maintained by its
          community.
        </p>
        <div className={styles.buttons}>
          <Link
            className="button button--secondary button--lg"
            to="/docs/v1/hosting/intro"
          >
            Self-hosting guide
          </Link>
          <Link
            className="button button--outline button--secondary button--lg"
            href={repositoryUrl}
          >
            GitHub
          </Link>
        </div>
      </div>
    </header>
  );
}

function PartsOfTheSite(): React.JSX.Element {
  return (
    <section className={clsx("hero hero--primary", styles.heroBanner)}>
      <div className="container">
        <h2 className="hero__title">Documentation</h2>
        <div className="row">
          <div className={clsx("col col--4")}>
            <div className="text--center padding-horiz--md">
              <h3>Self-hosting</h3>
              <p>Install and configure AnthroRMS on your own server</p>
              <div className={styles.buttons}>
                <Link
                  className="button button--secondary button--lg"
                  to="/docs/v1/hosting/intro"
                >
                  Self-hosting guide
                </Link>
              </div>
            </div>
          </div>
          <div className={clsx("col col--4")}>
            <div className="text--center padding-horiz--md">
              <h3>User guide</h3>
              <p>For the people who use your installation day to day</p>
              <div className={styles.buttons}>
                <Link
                  className="button button--secondary button--lg"
                  to="/docs/v1/user-guide/intro"
                >
                  User guide
                </Link>
              </div>
            </div>
          </div>
          <div className={clsx("col col--4")}>
            <div className="text--center padding-horiz--md">
              <h3>Contributing</h3>
              <p>Report a bug, improve the docs or send a pull request</p>
              <div className={styles.buttons}>
                <Link
                  className="button button--secondary button--lg"
                  to="/docs/v1/contributor/intro"
                >
                  Contribution guide
                </Link>
              </div>
            </div>
          </div>
        </div>
      </div>
    </section>
  );
}

export default function Home(): React.JSX.Element {
  return (
    <Layout
      title="Open source, self-hosted rental management for theatre, AV and broadcast"
      description="AnthroRMS, a free, open source, self-hosted rental management system for theatre, AV and broadcast, maintained by its community. Based on AdamRMS by Bithell Studios Ltd."
    >
      <CreditNotice />
      <HomepageHeader />
      <main>
        <HomepageFeatures />
      </main>
      <PartsOfTheSite />
    </Layout>
  );
}
