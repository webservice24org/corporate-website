import { Link } from "@inertiajs/react";
import { useState } from "react";
import type { User } from "@/types";

export type ProfilePanel = "cms" | "erp" | "accounting" | "employee";

export function ProfileAvatar({name, photo, className = "size-10"}: {name: string; photo?: string | null; className?: string}) {
    const [failed, setFailed] = useState<string | null>(null);
    const src = photo && !photo.startsWith("/") && !photo.includes("\\") && photo.split("/").every(part => part && part !== "." && part !== "..") 
        ? "/storage/" + photo.split("/").map(encodeURIComponent).join("/") : null;
    const initials = name.trim().split(/\s+/).slice(0,2).map(part => Array.from(part)[0]).join("").toUpperCase() || "U";
    return <span className={`inline-flex shrink-0 items-center justify-center overflow-hidden rounded-full border border-slate-200 bg-indigo-50 text-sm font-semibold text-indigo-700 ${className}`}>
        {src && src !== failed ? <img src={src} alt="" className="h-full w-full object-cover" onError={() => setFailed(src)}/> : initials}
    </span>;
}

export default function TopbarProfile({user, panel, secondary, photo}: {user?: User | null; panel: ProfilePanel; secondary?: string; photo?: string | null}) {
    if (!user) return null;
    return <Link href={`/profile?panel=${panel}`} aria-label={`My profile — ${user.name}`} title="My profile" className="flex min-w-0 items-center gap-2 rounded-lg p-1 text-slate-800 transition hover:bg-slate-100 focus-visible:outline focus-visible:outline-2 focus-visible:outline-indigo-500">
        <div className="hidden min-w-0 text-right sm:block">
            <p className="max-w-[12rem] truncate text-sm font-semibold">{user.name}</p>
            <p className="max-w-[12rem] truncate text-xs text-slate-500">{secondary ?? user.email}</p>
        </div>
        <ProfileAvatar name={user.name} photo={user.profile_photo || photo}/>
    </Link>;
}
