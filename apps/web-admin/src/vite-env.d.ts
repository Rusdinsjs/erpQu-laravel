/// <reference types="vite/client" />

interface ImportMetaEnv {
  readonly VITE_DEMO_TENANT_ID?: string;
  readonly VITE_POS_URL?: string;
}

interface ImportMeta {
  readonly env: ImportMetaEnv;
}
