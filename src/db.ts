/** A small promise wrapper around IndexedDB. */
import type { Song } from './library';

export interface CacheEntry {
  id: string;
  /** File name inside the origin private file system. */
  file: string;
  size: number;
  type: string;
  lastPlayed: number;
  /** "Saved" by the user: never removed to make room. */
  pinned: boolean;
}

interface Stores {
  added: Song;
  cache: CacheEntry;
  settings: { id: string; value: unknown };
}
type StoreName = keyof Stores;

const done = <T>(request: IDBRequest<T>): Promise<T> => new Promise((resolve, reject) => {
  request.onsuccess = () => resolve(request.result);
  request.onerror = () => reject(request.error);
});

export class Db {
  private constructor(private readonly db: IDBDatabase) {}

  static async open(name = 'cacophony'): Promise<Db> {
    const request = indexedDB.open(name, 1);
    request.onupgradeneeded = () => {
      for (const store of ['added', 'cache', 'settings'] satisfies StoreName[]) {
        request.result.createObjectStore(store, { keyPath: 'id' });
      }
    };
    return new Db(await done(request));
  }

  all<S extends StoreName>(store: S): Promise<Stores[S][]> {
    return done(this.db.transaction(store).objectStore(store).getAll());
  }

  async put<S extends StoreName>(store: S, ...values: Stores[S][]): Promise<void> {
    await this.write(store, s => values.forEach(v => s.put(v)));
  }

  async delete(store: StoreName, id: string): Promise<void> {
    await this.write(store, s => s.delete(id));
  }

  async setting<T>(id: string, fallback: T): Promise<T> {
    const row = await done(this.db.transaction('settings').objectStore('settings').get(id));
    return row ? row.value as T : fallback;
  }

  /** Every setting whose id starts with these characters. */
  settingsUnder(prefix: string): Promise<Stores['settings'][]> {
    return done(this.db.transaction('settings').objectStore('settings').getAll(IDBKeyRange.bound(prefix, prefix + '\uffff')));
  }

  private write(store: StoreName, work: (s: IDBObjectStore) => void): Promise<void> {
    return new Promise((resolve, reject) => {
      const tx = this.db.transaction(store, 'readwrite');
      tx.oncomplete = () => resolve();
      tx.onerror = tx.onabort = () => reject(tx.error);
      work(tx.objectStore(store));
    });
  }
}
