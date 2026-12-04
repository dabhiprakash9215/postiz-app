import { useEffect } from 'react';

interface ScriptProps {
  src?: string;
  id?: string;
  strategy?: string;
  onLoad?: () => void;
  onError?: (e: any) => void;
  children?: string;
  dangerouslySetInnerHTML?: { __html: string };
  [key: string]: any;
}

export default function Script({
  src,
  id,
  strategy: _strategy,
  onLoad,
  onError,
  children,
  dangerouslySetInnerHTML,
  ...rest
}: ScriptProps) {
  useEffect(() => {
    if (id && document.getElementById(id)) return;
    const script = document.createElement('script');
    if (id) script.id = id;
    if (src) {
      script.src = src;
      script.async = true;
    }
    if (children) {
      script.textContent = children;
    } else if (dangerouslySetInnerHTML?.__html) {
      script.textContent = dangerouslySetInnerHTML.__html;
    }
    Object.entries(rest).forEach(([k, v]) => {
      if (typeof v === 'string') script.setAttribute(k, v);
    });
    if (onLoad) script.onload = onLoad;
    if (onError) script.onerror = onError;
    document.body.appendChild(script);
  }, [src, id]);

  return null;
}
