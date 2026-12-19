import { devices } from "@playwright/test";
import { test, expect } from "../fixtures";

/**
 * The sidebar's scrollbar (OverlayScrollbars) appeared when a pointer entered the sidebar and hid when it left. An
 * iPhone treats a tap that makes something appear or disappear as a hover and waits for a second tap, so every link,
 * in the menu or anywhere else, needed two taps. On a touch screen the scrollbar now only shows while it scrolls.
 */
const sidebarScrollbarAutoHide = () =>
  // @ts-expect-error jQuery and its OverlayScrollbars plugin are loaded by the page
  $(".sidebar").overlayScrollbars().options().scrollbars.autoHide as string;

test("on a touch screen the sidebar's scrollbar doesn't come and go with the pointer", async ({ browser, page }) => {
  const cookies = await page.context().cookies();
  const { defaultBrowserType, ...iPhone } = devices["iPhone 13"];
  const touch = await browser.newContext({ ...iPhone });
  await touch.addCookies(cookies);
  const phone = await touch.newPage();
  await phone.goto("/", { waitUntil: "load" });
  await expect.poll(() => phone.evaluate(sidebarScrollbarAutoHide)).toBe("scroll");
  await touch.close();
});

test("with a mouse the sidebar's scrollbar still shows when the pointer is over it", async ({ page }) => {
  await page.goto("/", { waitUntil: "load" });
  await expect.poll(() => page.evaluate(sidebarScrollbarAutoHide)).toBe("l");
});
