import type { NextConfig } from "next";

const nextConfig: NextConfig = {
  // Instruksi agent ada di CLAUDE.md root; jangan buat AGENTS.md otomatis.
  agentRules: false,
  cacheComponents: true,
  partialPrefetching: true,
};

export default nextConfig;
