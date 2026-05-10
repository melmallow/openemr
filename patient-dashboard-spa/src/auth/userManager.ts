import { UserManager } from 'oidc-client-ts';
import { createUserManagerSettings } from './oidcSettings';

/** Single shared instance so LoginPage can call sign-in directly (errors throw instead of being swallowed by react-oidc-context). */
export const userManager = new UserManager(createUserManagerSettings());
