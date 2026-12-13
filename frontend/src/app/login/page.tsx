"use client";
import { DOH_SEAL_SRC } from "@/lib/assets";

import { useState, useSyncExternalStore, type FormEvent } from "react";
import Image from "next/image";
import { useRouter } from "next/navigation";
import { ApiValidationError, describeApiError, login } from "@/lib/api";
import { safeNextPath } from "../dashboard/reportLink";

const REMEMBERED_EMAIL_KEY = "elmis.rememberedEmail";

function readRememberedEmail(): string | null {
  try {
    return window.localStorage.getItem(REMEMBERED_EMAIL_KEY);
  } catch {

    return null;
  }
}

function subscribeToNothing(): () => void {
  return () => {};
}

function readNothing(): null {
  return null;
}

function writeRememberedEmail(email: string | null): void {
  try {
    if (email === null) {
      window.localStorage.removeItem(REMEMBERED_EMAIL_KEY);
    } else {
      window.localStorage.setItem(REMEMBERED_EMAIL_KEY, email);
    }
  } catch {

  }
}

export default function LoginPage() {
  const router = useRouter();
  const remembered = useSyncExternalStore(subscribeToNothing, readRememberedEmail, readNothing);
  const [emailDraft, setEmail] = useState<string | null>(null);
  const [password, setPassword] = useState("");
  const [showPassword, setShowPassword] = useState(false);
  const [rememberDraft, setRemember] = useState<boolean | null>(null);
  const [agreed, setAgreed] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);

  const email = emailDraft ?? remembered ?? "";
  const remember = rememberDraft ?? remembered !== null;

  async function handleSubmit(event: FormEvent) {
    event.preventDefault();
    setError(null);
    setSubmitting(true);

    try {
      await login(email, password);

      writeRememberedEmail(remember ? email : null);
      router.push(safeNextPath(window.location.search) ?? "/dashboard");
    } catch (err) {
      if (err instanceof ApiValidationError) {
        setError(err.errors.email?.[0] ?? "Invalid email or password.");
      } else {
        setError(describeApiError(err));
      }
    } finally {
      setSubmitting(false);
    }
  }

  return (
    <div
      className="min-h-screen flex items-center justify-center p-6 relative overflow-hidden"
      style={{ backgroundColor: "var(--surface-app)" }}
    >
      <div
        className="absolute -top-40 -left-40 w-[26rem] h-[26rem] rounded-full pointer-events-none"
        style={{
          background:
            "linear-gradient(135deg, var(--series-1-650), var(--series-1))",
        }}
      />
      <div
        className="absolute -bottom-48 -right-48 w-[30rem] h-[30rem] rounded-full pointer-events-none"
        style={{
          background:
            "linear-gradient(135deg, var(--series-1), var(--series-1-650))",
        }}
      />

      <div
        className="relative w-full max-w-5xl rounded-3xl shadow-2xl overflow-hidden flex ring-1"
        style={{
          backgroundColor: "var(--surface-1)",
          ["--tw-ring-color" as string]: "rgba(0,0,0,0.04)",
        }}
      >

        <div
          className="hidden lg:flex lg:w-1/2 relative flex-col justify-between p-12 overflow-hidden text-white"
          style={{
            background: "linear-gradient(135deg, var(--series-1-650), #0b3b45)",
          }}
        >
          <div className="relative flex items-center gap-4">
            <div className="w-44 h-44 rounded-full bg-white shrink-0 flex items-center justify-center p-2.5 shadow-lg overflow-hidden">
              <Image
                src={DOH_SEAL_SRC}
                alt="Department of Health seal"
                width={176}
                height={176}
                className="w-full h-full object-contain"
              />
            </div>
            <div className="leading-tight">
              <p className="text-sm font-semibold">Republic of the Philippines</p>
              <p className="text-xs text-white/70">Department of Health</p>
            </div>
          </div>

          <div className="relative flex flex-col gap-4 max-w-md">
            <h1 className="text-4xl font-bold leading-tight">
              Hello ELMIS! <span className="inline-block">👋</span>
            </h1>
            <p className="text-white/80 leading-relaxed">
              The Electronic Logistics Management Information System built for
              the Supply Chain Management Service — track stock, manage
              warehouses, and move commodities with full visibility from
              source to last mile.
            </p>
          </div>

          <div className="relative text-xs text-white/60">
            © {new Date().getFullYear()} ELMIS · Supply Chain Management
            Service. All rights reserved.
          </div>
        </div>


        <div
          className="flex-1 flex items-center justify-center p-8 sm:p-14"
          style={{ backgroundColor: "var(--surface-1)" }}
        >
          <div className="w-full max-w-sm flex flex-col gap-7">
            <div className="leading-tight">
              <p className="text-xs mt-1" style={{ color: "var(--text-muted)" }}>
                Electronic Logistics Management Information System
              </p>
              <p className="text-xs" style={{ color: "var(--text-muted)" }}>
                Supply Chain Management Service
              </p>
            </div>

            <div className="flex flex-col gap-6">
              <div>
                <h2
                  className="text-2xl font-bold"
                  style={{ color: "var(--text-primary)" }}
                >
                  Welcome Back!
                </h2>
                <p
                  className="text-sm mt-1.5"
                  style={{ color: "var(--text-secondary)" }}
                >
                  Sign in with your ELMIS account to continue.
                </p>
              </div>

              {error && (
                <div
                  className="text-xs rounded-lg px-3.5 py-2.5"
                  style={{
                    backgroundColor:
                      "color-mix(in oklab, var(--status-critical) 10%, transparent)",
                    color: "var(--status-critical)",
                  }}
                >
                  {error}
                </div>
              )}

              <form onSubmit={handleSubmit} className="flex flex-col gap-5">
                <div className="flex flex-col gap-1.5">
                  <label
                    htmlFor="email"
                    className="text-xs font-medium"
                    style={{ color: "var(--text-secondary)" }}
                  >
                    Email address
                  </label>
                  <input
                    id="email"
                    name="email"
                    type="email"
                    required
                    autoFocus
                    autoComplete="username"
                    placeholder="you@scms.gov"
                    value={email}
                    onChange={(e) => setEmail(e.target.value)}
                    className="w-full rounded-xl border px-4 py-3 text-sm transition-shadow focus:outline-none focus:ring-2"
                    style={{
                      borderColor: "var(--border-hairline)",
                      backgroundColor: "var(--surface-page)",
                      color: "var(--text-primary)",
                      ["--tw-ring-color" as string]:
                        "color-mix(in oklab, var(--series-1) 35%, transparent)",
                    }}
                  />
                </div>

                <div className="flex flex-col gap-1.5">
                  <label
                    htmlFor="password"
                    className="text-xs font-medium"
                    style={{ color: "var(--text-secondary)" }}
                  >
                    Password
                  </label>
                  <div className="relative">
                    <input
                      id="password"
                      name="password"
                      type={showPassword ? "text" : "password"}
                      required
                      autoComplete="current-password"
                      placeholder="••••••••"
                      value={password}
                      onChange={(e) => setPassword(e.target.value)}
                      className="w-full rounded-xl border pl-4 pr-16 py-3 text-sm transition-shadow focus:outline-none focus:ring-2"
                      style={{
                        borderColor: "var(--border-hairline)",
                        backgroundColor: "var(--surface-page)",
                        color: "var(--text-primary)",
                        ["--tw-ring-color" as string]:
                          "color-mix(in oklab, var(--series-1) 35%, transparent)",
                      }}
                    />
                    <button
                      type="button"
                      onClick={() => setShowPassword((v) => !v)}

                      aria-pressed={showPassword}
                      aria-controls="password"
                      aria-label={showPassword ? "Hide password" : "Show password"}
                      className="absolute right-3 top-1/2 -translate-y-1/2 text-xs font-medium px-1.5 py-1 rounded-md hover:opacity-70 focus:outline-none focus:ring-2"
                      style={{
                        color: "var(--text-secondary)",
                        ["--tw-ring-color" as string]:
                          "color-mix(in oklab, var(--series-1) 35%, transparent)",
                      }}
                    >
                      {showPassword ? "Hide" : "Show"}
                    </button>
                  </div>
                </div>

                <div className="flex items-center gap-2">
                  <input
                    id="remember-me"
                    type="checkbox"
                    checked={remember}
                    onChange={(e) => setRemember(e.target.checked)}
                    className="w-4 h-4 rounded shrink-0"
                    style={{ accentColor: "var(--series-1)" }}
                  />
                  <label
                    htmlFor="remember-me"
                    className="text-xs"
                    style={{ color: "var(--text-secondary)" }}
                  >
                    Remember my email address on this device
                  </label>
                </div>

                <div className="flex items-start gap-2">
                  <input
                    id="privacy-agree"
                    type="checkbox"
                    checked={agreed}
                    onChange={(e) => setAgreed(e.target.checked)}
                    className="mt-0.5 w-4 h-4 rounded shrink-0"
                    style={{ accentColor: "var(--series-1)" }}
                  />
                  <label
                    htmlFor="privacy-agree"
                    className="text-xs"
                    style={{ color: "var(--text-secondary)" }}
                  >
                    I have read and agree with the terms of the privacy notice
                    <br />
                    <a
                      href="#"
                      className="font-medium underline"
                      style={{ color: "var(--text-primary)" }}
                    >
                      To read the full privacy notice please click on this
                      link.
                    </a>
                  </label>
                </div>

                <button
                  type="submit"
                  disabled={!agreed || submitting}
                  className="w-full rounded-xl py-3 text-sm font-semibold text-white shadow-sm transition-all hover:opacity-90 hover:shadow-md disabled:opacity-40 disabled:cursor-not-allowed disabled:shadow-none disabled:hover:opacity-40"
                  style={{ backgroundColor: "var(--series-1)" }}
                >
                  {submitting ? "Signing in…" : "Login Now"}
                </button>
              </form>

              <p
                className="text-center text-xs"
                style={{ color: "var(--text-muted)" }}
              >
                Forgot password?{" "}
                <a
                  href="#"
                  className="font-medium underline"
                  style={{ color: "var(--text-primary)" }}
                >
                  Click here
                </a>
              </p>
            </div>
          </div>
        </div>
      </div>
    </div>
  );
}
