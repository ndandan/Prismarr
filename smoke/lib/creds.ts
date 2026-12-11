// The seeded admin (smoke/seed.sh). The password lives only in run.sh's
// environment and the throwaway database.
export const EMAIL = 'smoke@example.test';

export function password(): string {
  const p = process.env.SMOKE_PASSWORD;
  if (!p) throw new Error('SMOKE_PASSWORD is not set: run the suite through smoke/run.sh');
  return p;
}
