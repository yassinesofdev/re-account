"use client";

import { createContext, useCallback, useContext, useEffect, useState, type ReactNode } from "react";
import { api, ApiError } from "./api";
import type { Organization, User } from "./types";

type AuthState = {
  user: User | null;
  organizations: Organization[];
  loading: boolean;
  refresh: () => Promise<User | null>;
  refreshOrganizations: () => Promise<void>;
  logout: () => Promise<void>;
};

const AuthContext = createContext<AuthState | null>(null);

export function AuthProvider({ children }: { children: ReactNode }) {
  const [user, setUser] = useState<User | null>(null);
  const [organizations, setOrganizations] = useState<Organization[]>([]);
  const [loading, setLoading] = useState(true);

  const refresh = useCallback(async () => {
    try {
      const { user } = await api.get<{ user: User }>("/auth/me", { skipAuthRedirect: true });
      setUser(user);
      return user;
    } catch (err) {
      if (err instanceof ApiError && err.status === 401) {
        setUser(null);
        return null;
      }
      throw err;
    } finally {
      setLoading(false);
    }
  }, []);

  const refreshOrganizations = useCallback(async () => {
    const { organizations } = await api.get<{ organizations: Organization[] }>("/orgs", {
      skipAuthRedirect: true,
    });
    setOrganizations(organizations);
  }, []);

  useEffect(() => {
    refresh();
  }, [refresh]);

  // A tab coming back into view re-checks the session, so a browser signed out by another
  // device's sign-in shows /login with the reason without waiting for the next action.
  useEffect(() => {
    if (!user) return;
    const onVisible = () => {
      if (document.visibilityState === "visible") refresh().catch(() => {});
    };
    document.addEventListener("visibilitychange", onVisible);
    return () => document.removeEventListener("visibilitychange", onVisible);
  }, [user, refresh]);

  useEffect(() => {
    if (user) refreshOrganizations();
    else setOrganizations([]);
  }, [user, refreshOrganizations]);

  const logout = useCallback(async () => {
    await api.post("/auth/logout");
    setUser(null);
    setOrganizations([]);
    window.location.href = "/login";
  }, []);

  return (
    <AuthContext.Provider value={{ user, organizations, loading, refresh, refreshOrganizations, logout }}>
      {children}
    </AuthContext.Provider>
  );
}

export function useAuth(): AuthState {
  const ctx = useContext(AuthContext);
  if (!ctx) throw new Error("useAuth must be used within AuthProvider");
  return ctx;
}
