---
sidebar_position: 1
title: Introduction
---

# Developing for the Website

The `website/` directory of [this repository](https://github.com/itsitrio/adam-rms) contains the website for the open source edition of the AnthroRMS Rental Management System, a [Docusaurus](https://docusaurus.io/) site. You're currently on this site.

It also serves as the documentation for the site, and its API. It is community maintained and written, and covered by the same licence as the main source code. It is included in the same repo such that changes in the API and features can be included in the same PR.
## Building it for another repository

The site's GitHub, issue, release, Docker image and edit links name the repository it is built from. Set `ADAMRMS_REPOSITORY` to `owner/name` when you build it (GitHub Actions sets `GITHUB_REPOSITORY`, which is used if it is not); otherwise the links name `itsitrio/adam-rms`. On Cloudflare, add `ADAMRMS_REPOSITORY` as a build variable. Pages are cached between local builds, so run `npx docusaurus clear` before building for a different repository.
