import type { Page } from '@playwright/test';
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
