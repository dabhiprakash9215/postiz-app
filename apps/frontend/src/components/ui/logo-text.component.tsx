import React from 'react';

export const LogoMarkComponent = ({ size = 32 }: { size?: number }) => {
  return (
    <svg
      width={size}
      height={size}
      viewBox="0 0 36 36"
      fill="none"
      xmlns="http://www.w3.org/2000/svg"
      aria-hidden="true"
    >
      {/* Warm coral back card */}
      <rect
        x="2"
        y="5.5"
        width="25"
        height="27"
        rx="7"
        transform="rotate(-9 2 5.5)"
        fill="#FF5B1F"
      />
      {/* Crisp dark foreground card */}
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
      {/* Stylized geometric "S" monogram */}
      <path
        d="M23.8 11.4C23.8 9.9 22.1 9 19.7 9C17.3 9 15.8 10.1 15.8 11.8C15.8 13.5 17.3 14.3 20 14.9C22.7 15.5 24.4 16.5 24.4 18.8C24.4 21 22.4 22.6 19.5 22.6C16.7 22.6 15.1 21.3 14.8 19.6"
        stroke="white"
        strokeWidth="2.8"
        strokeLinecap="round"
        strokeLinejoin="round"
      />
    </svg>
  );
};

export const LogoTextComponent = () => {
  return (
    <span className="inline-flex items-center gap-[9px] select-none">
      <LogoMarkComponent size={32} />
      <span className="text-[22px] leading-none font-[800] tracking-[-0.04em] text-current">
        socialite
      </span>
    </span>
  );
};
