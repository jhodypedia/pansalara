/**
 * Elena design tokens.
 *
 * Source of truth for the palette, spacing, radius, and typography used by both
 * Next.js apps. The palette is exactly the one specified in the product brief:
 * solid colors only, in both themes.
 *
 * There is deliberately no gradient token. `pnpm lint` (apps) rejects any
 * `linear-gradient` / `radial-gradient` / `bg-gradient-*` usage, so a gradient
 * cannot enter the UI even by accident.
 */

/* -------------------------------------------------------------------------- */
/* Light theme                                                                */
/* -------------------------------------------------------------------------- */

export const light = {
  /** Page background. */
  background: '#F8FAFC',
  /** Card / panel surface. */
  surface: '#FFFFFF',
  /** Secondary surface (table header, sidebar). */
  surfaceMuted: '#F1F5F9',
  /** Primary text. */
  text: '#111827',
  /** Secondary text. */
  textMuted: '#64748B',
  /** Borders and dividers. */
  border: '#E5E7EB',
  /** Primary action. */
  primary: '#2563EB',
  /** Success / connected. */
  success: '#16A34A',
  /** Warning / needs attention. */
  warning: '#D97706',
  /** Danger / failed. */
  danger: '#DC2626',
} as const;

/* -------------------------------------------------------------------------- */
/* Dark theme                                                                 */
/* -------------------------------------------------------------------------- */

export const dark = {
  background: '#09090B',
  surface: '#18181B',
  surfaceMuted: '#202024',
  text: '#FAFAFA',
  textMuted: '#A1A1AA',
  border: '#303036',
  primary: '#3B82F6',
  success: '#22C55E',
  warning: '#F59E0B',
  danger: '#EF4444',
} as const;

export type ThemeColors = typeof light;

/* -------------------------------------------------------------------------- */
/* Semantic status → color mapping                                            */
/* -------------------------------------------------------------------------- */

/**
 * Status colours are semantic, not decorative. Every status the API can return
 * maps to exactly one token so the same state never renders two ways.
 */
export const statusColor = {
  // Device
  CONNECTED: 'success',
  WAITING_FOR_QR: 'warning',
  WAITING_FOR_PAIRING: 'warning',
  INITIALIZING: 'textMuted',
  RECONNECTING: 'warning',
  DISCONNECTED: 'textMuted',
  AUTHENTICATION_FAILED: 'danger',
  LOGGED_OUT: 'danger',
  ERROR: 'danger',
  CREATED: 'textMuted',

  // Message / recipient
  QUEUED: 'textMuted',
  PROCESSING: 'primary',
  SENT: 'primary',
  DELIVERED: 'success',
  READ: 'success',
  FAILED: 'danger',
  SKIPPED: 'textMuted',
  CANCELLED: 'textMuted',
  UNKNOWN: 'warning',
  RETRY_READY: 'warning',

  // Campaign / lane
  DRAFT: 'textMuted',
  SCHEDULED: 'primary',
  PREPARING: 'primary',
  RUNNING: 'primary',
  PAUSING: 'warning',
  PAUSED: 'warning',
  PAUSED_DEVICE: 'warning',
  PAUSED_ENGINE: 'warning',
  PAUSED_ACCOUNT_LIMIT: 'danger',
  COMPLETED: 'success',
} as const;

export type StatusKey = keyof typeof statusColor;

/* -------------------------------------------------------------------------- */
/* Spacing, radius, typography                                                 */
/* -------------------------------------------------------------------------- */

export const spacing = {
  xs: '0.25rem',
  sm: '0.5rem',
  md: '0.75rem',
  lg: '1rem',
  xl: '1.5rem',
  '2xl': '2rem',
  '3xl': '3rem',
} as const;

export const radius = {
  sm: '0.25rem',
  md: '0.5rem',
  lg: '0.75rem',
  xl: '1rem',
  full: '9999px',
} as const;

export const typography = {
  fontSans: 'ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif',
  fontMono: 'ui-monospace, SFMono-Regular, "SF Mono", Menlo, Consolas, monospace',
  size: {
    xs: '0.75rem',
    sm: '0.875rem',
    base: '1rem',
    lg: '1.125rem',
    xl: '1.25rem',
    '2xl': '1.5rem',
    '3xl': '1.875rem',
  },
  weight: {
    normal: 400,
    medium: 500,
    semibold: 600,
    bold: 700,
  },
} as const;

/** Converts the token object into CSS custom properties for a theme selector. */
export function toCssVariables(theme: ThemeColors, prefix = ''): Record<string, string> {
  const variables: Record<string, string> = {};
  for (const [key, value] of Object.entries(theme)) {
    const name = key.replace(/([A-Z])/g, '-$1').toLowerCase();
    variables[`--elena-${prefix}${name}`] = value;
  }
  return variables;
}
