export function Logo({ collapsed = false, inverted = false }: { collapsed?: boolean; inverted?: boolean }) {
  return (
    <div className="inline-flex items-center gap-2.5 select-none">
      <svg
        width="34"
        height="34"
        viewBox="0 0 36 36"
        fill="none"
        xmlns="http://www.w3.org/2000/svg"
        aria-hidden="true"
        className="shrink-0 drop-shadow-xs"
      >
        <rect
          x="2"
          y="5.5"
          width="25"
          height="27"
          rx="7"
          transform="rotate(-9 2 5.5)"
          fill="#FF5B1F"
        />
        <rect
          x="7.5"
          y="3"
          width="25"
          height="27"
          rx="7"
          fill="#141417"
          stroke="white"
          strokeWidth="1.5"
        />
        <path
          d="M23.8 11.4C23.8 9.9 22.1 9 19.7 9C17.3 9 15.8 10.1 15.8 11.8C15.8 13.5 17.3 14.3 20 14.9C22.7 15.5 24.4 16.5 24.4 18.8C24.4 21 22.4 22.6 19.5 22.6C16.7 22.6 15.1 21.3 14.8 19.6"
          stroke="white"
          strokeWidth="2.8"
          strokeLinecap="round"
          strokeLinejoin="round"
        />
      </svg>
      {!collapsed && (
        <div className="flex items-center gap-2">
          <span
            className={`text-[21px] font-extrabold tracking-[-0.04em] ${
              inverted ? 'text-white' : 'text-ink'
            }`}
          >
            socialite
          </span>
          <span className="rounded-full border border-brand/25 bg-brand/10 px-2 py-0.5 text-[10px] font-bold uppercase tracking-[0.08em] text-brand">
            Admin
          </span>
        </div>
      )}
    </div>
  );
}
