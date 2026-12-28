import { expect, type Page } from '@playwright/test';
import { PASSWORD } from './api';

export const unique = (label: string) => `${label} ${Date.now().toString(36)}`;

/** Fills the login form on the current page (the app has already redirected to it). */
export async function logIn(page: Page, email: string) {
  await page.getByLabel('Email').fill(email);
  await page.getByLabel('Password').fill(PASSWORD);
  await page.getByRole('button', { name: 'Log in' }).click();
}

/** From any staff screen to the role's request list, through the navigation. */
export const openRequests = (page: Page) =>
  page.getByRole('navigation', { name: 'Main' }).getByRole('link', { name: 'Requests' }).click();

/** The next page.goto must not overtake the logout: it waits for the login page. */
export async function logOut(page: Page) {
  await page.getByRole('button', { name: 'Log out' }).click();
  await expect(page).toHaveURL(/\/login$/);
}

/** Opens a page as this user; the page is left logged out by the previous step. */
export async function openAs(page: Page, email: string, path: string) {
  await page.goto(path);
  await logIn(page, email);
  await expect(page.getByRole('button', { name: 'Log out' })).toBeVisible();
}

/** Bodies of the POSTs the browser sends to a request's `action` from now on, oldest first. */
export function recordPosts(page: Page, action: RegExp): { path: string; body: Record<string, unknown> }[] {
  const posts: { path: string; body: Record<string, unknown> }[] = [];
  page.on('request', (r) => {
    const { pathname } = new URL(r.url());
    if (r.method() === 'POST' && action.test(pathname)) posts.push({ path: pathname, body: r.postDataJSON() });
  });
  return posts;
}
