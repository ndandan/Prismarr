import type { APIRequestContext } from '@playwright/test';

export interface Write {
  method: string;
  path: string;
  query: Record<string, string>;
  body: any;
}

const URL = 'http://stub:8080/__smoke/writes';

/** Forget what the services received so far. */
export async function clearWrites(request: APIRequestContext): Promise<void> {
  await request.delete(URL);
}

/** What the services received on `path` (their own address, as in smoke/fixtures). */
export async function writesTo(request: APIRequestContext, path: string): Promise<Write[]> {
  return ((await (await request.get(URL)).json()) as Write[]).filter((w) => w.path === path);
}
