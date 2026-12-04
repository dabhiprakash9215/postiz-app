import { useEffect } from 'react';

type Props = { id: string } & ({ src: string; children?: never } | { src?: never; children: string });

export function BrowserScript({ id, src, children }: Props) {
  useEffect(() => {
    if (document.getElementById(id)) return;
    const script = document.createElement('script');
    script.id = id;
    if (src) {
      script.src = src;
      script.async = true;
    } else {
      script.textContent = children;
    }
    document.body.appendChild(script);
  }, [id, src, children]);

  return null;
}
