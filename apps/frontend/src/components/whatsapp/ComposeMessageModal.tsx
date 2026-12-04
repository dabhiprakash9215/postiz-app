import { useCallback, useEffect, useState, type FormEvent } from 'react';
import clsx from 'clsx';
import { WaButton, WaFeedback, WaField, waFieldClass } from './WhatsAppUI';

export type ComposeApi = <T>(path: string, method?: string, body?: object) => Promise<T>;

export type ComposePhone = {
  id: string;
  phone_number_id: string;
  display_number: string;
  label: string | null;
  enabled: boolean;
  last_event_at: string | null;
  members: string[];
  account: string;
};

export type ComposeContact = {
  id: string;
  number_id: string;
  recipient: string;
  name: string | null;
  label: string | null;
  account_name: string;
  display_number: string;
  last_inbound_at: string | null;
  resolved: boolean;
  opted_in_at: string | null;
  opted_out_at: string | null;
  assignee_id: string | null;
  assignee: string | null;
  unread: number;
  chatbot_handoff: boolean | null;
};

export type ComposeTemplate = {
  id: string;
  name: string;
  language: string;
  status: string;
  category: string;
  components?: { type: string; text?: string }[];
};

export type ComposeTarget = { numberId?: string; recipient?: string; name?: string };

function extractTemplateVariables(template?: ComposeTemplate) {
  const body = template?.components?.find((component) => component.type === 'BODY')?.text ?? '';
  const variables = [
    ...new Set(Array.from(body.matchAll(/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/g), (match) => match[1])),
  ];
  return variables.every((variable) => /^\d+$/.test(variable))
    ? variables.sort((a, b) => Number(a) - Number(b))
    : variables;
}

export function ComposeMessageModal({
  target,
  numbers,
  api,
  onClose,
  onSent,
}: {
  target: ComposeTarget;
  numbers: ComposePhone[];
  api: ComposeApi;
  onClose: () => void;
  onSent: (contact?: ComposeContact) => void;
}) {
  const [senderId, setSenderId] = useState(
    target.numberId && numbers.some((item) => item.id === target.numberId)
      ? target.numberId
      : numbers[0]?.id ?? ''
  );
  const [recipient, setRecipient] = useState(target.recipient ?? '');
  const [name, setName] = useState(target.name ?? '');
  const [mode, setMode] = useState<'text' | 'template'>('text');
  const [text, setText] = useState('');
  const [templateId, setTemplateId] = useState('');
  const [params, setParams] = useState<Record<string, string>>({});
  const [optIn, setOptIn] = useState(true);
  const [consentSource, setConsentSource] = useState('Direct WhatsApp send');
  const [submitting, setSubmitting] = useState(false);
  const [error, setError] = useState('');

  const [contacts, setContacts] = useState<ComposeContact[]>([]);
  const [templates, setTemplates] = useState<ComposeTemplate[]>([]);
  const [templatesLoading, setTemplatesLoading] = useState(false);
  const [templatesError, setTemplatesError] = useState('');

  useEffect(() => {
    const onKeyDown = (event: KeyboardEvent) => {
      if (event.key === 'Escape' && !submitting) onClose();
    };
    window.addEventListener('keydown', onKeyDown);
    return () => window.removeEventListener('keydown', onKeyDown);
  }, [onClose, submitting]);

  useEffect(() => {
    if (!senderId) {
      setContacts([]);
      return;
    }
    let active = true;
    api<{ data: ComposeContact[] }>('/contacts?number_id=' + senderId)
      .then((res) => {
        if (active) setContacts(res.data ?? []);
      })
      .catch(() => {
        if (active) setContacts([]);
      });
    return () => {
      active = false;
    };
  }, [api, senderId]);

  const loadTemplates = useCallback(() => {
    if (mode !== 'template' || !senderId) return;
    let active = true;
    setTemplatesLoading(true);
    setTemplatesError('');
    api<{ templates: ComposeTemplate[] }>('/numbers/' + senderId + '/templates')
      .then((res) => {
        if (active) setTemplates(res.templates ?? []);
      })
      .catch((failure) => {
        if (active) {
          setTemplates([]);
          setTemplatesError(failure instanceof Error ? failure.message : String(failure));
        }
      })
      .finally(() => {
        if (active) setTemplatesLoading(false);
      });
    return () => {
      active = false;
    };
  }, [api, mode, senderId]);

  useEffect(() => loadTemplates(), [loadTemplates]);

  const approvedTemplates = templates.filter((item) => item.status === 'APPROVED');
  const selectedTemplate =
    approvedTemplates.find((item) => item.id === templateId) ?? approvedTemplates[0];
  const variables = extractTemplateVariables(selectedTemplate);
  const templateBody =
    selectedTemplate?.components?.find((component) => component.type === 'BODY')?.text ?? '';
  const renderedTemplate = variables.reduce(
    (body, variable) =>
      body.replace(
        new RegExp(
          '\\{\\{\\s*' + variable.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '\\s*\\}\\}',
          'g'
        ),
        params[variable] || `{{${variable}}}`
      ),
    templateBody
  );

  async function submit(event?: FormEvent) {
    event?.preventDefault();
    if (submitting) return;
    const normalized = recipient.replace(/[\s\-()]+/g, '');
    if (!normalized) {
      setError('Enter the recipient phone number with country code (e.g. +919876543210).');
      return;
    }
    setSubmitting(true);
    setError('');
    try {
      const payload =
        mode === 'template'
          ? {
              number_id: senderId,
              recipient: normalized,
              name: name.trim() || null,
              template: selectedTemplate?.name,
              language: selectedTemplate?.language,
              parameters: variables.map((variable) => params[variable] ?? ''),
              opt_in: optIn,
              consent_source: consentSource.trim() || 'Direct WhatsApp send',
            }
          : {
              number_id: senderId,
              recipient: normalized,
              name: name.trim() || null,
              text: text.trim(),
            };
      const result = await api<{ id: string; contact?: ComposeContact }>(
        '/messages',
        'POST',
        payload
      );
      onSent(result.contact);
    } catch (failure) {
      setError(failure instanceof Error ? failure.message : String(failure));
    } finally {
      setSubmitting(false);
    }
  }

  return (
    <div
      role="dialog"
      aria-modal="true"
      aria-label="Send WhatsApp message"
      className="fixed inset-0 z-50 flex items-center justify-center bg-[#141417]/60 p-[16px] backdrop-blur-xs"
      onClick={(event) => {
        if (event.target === event.currentTarget && !submitting) onClose();
      }}
    >
      <div className="wa-pop flex max-h-[92vh] w-full max-w-[580px] flex-col overflow-hidden rounded-[24px] border border-newBorder bg-newBgColorInner shadow-[0_28px_60px_-16px_rgba(20,20,23,0.45)]">
        <div className="flex items-center justify-between gap-[12px] bg-[#141417] px-[22px] py-[16px] text-white">
          <div className="flex items-center gap-[10px]">
            <span className="flex h-[32px] w-[32px] items-center justify-center rounded-[10px] bg-gradient-to-br from-[#25D366] to-[#059669] text-white">
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                <path
                  d="M22 2 11 13M22 2l-7 20-4-9-9-4 20-7Z"
                  stroke="currentColor"
                  strokeWidth="2"
                  strokeLinecap="round"
                  strokeLinejoin="round"
                />
              </svg>
            </span>
            <div>
              <h2 className="text-[16px] font-[800]">Send WhatsApp message</h2>
              <p className="text-[11.5px] text-white/65">
                Message any WhatsApp number directly from your connected sender.
              </p>
            </div>
          </div>
          <button
            type="button"
            aria-label="Close"
            disabled={submitting}
            onClick={onClose}
            className="flex h-[32px] w-[32px] items-center justify-center rounded-full border border-white/15 bg-white/10 text-white/80 hover:bg-white/20 hover:text-white cursor-pointer"
          >
            &times;
          </button>
        </div>

        <form
          onSubmit={(event) => void submit(event)}
          className="flex-1 space-y-[15px] overflow-y-auto p-[22px]"
        >
          <WaField label="From business number">
            <select
              className={waFieldClass + ' font-[600]'}
              value={senderId}
              disabled={submitting}
              onChange={(event) => {
                setSenderId(event.target.value);
                setTemplateId('');
                setParams({});
              }}
              required
            >
              {numbers.map((item) => (
                <option key={item.id} value={item.id}>
                  {item.account} &middot; {item.label || item.display_number} ({item.display_number}
                  )
                </option>
              ))}
            </select>
          </WaField>

          <div className="grid gap-[12px] sm:grid-cols-2">
            <WaField label="Recipient phone number">
              <input
                type="tel"
                list="wa-compose-contacts"
                className={waFieldClass}
                value={recipient}
                disabled={submitting}
                placeholder="+91 98765 43210"
                onChange={(event) => {
                  const next = event.target.value;
                  setRecipient(next);
                  const clean = next.replace(/[\s\-()]+/g, '').replace(/^\+/, '');
                  const match = contacts.find((c) => c.recipient === clean);
                  if (match?.name && !name) setName(match.name);
                }}
                required
              />
              <datalist id="wa-compose-contacts">
                {contacts.map((c) => (
                  <option key={c.id} value={'+' + c.recipient}>
                    {c.name || '+' + c.recipient}
                  </option>
                ))}
              </datalist>
            </WaField>

            <WaField label="Recipient name (optional)">
              <input
                type="text"
                className={waFieldClass}
                value={name}
                disabled={submitting}
                placeholder="Customer name"
                maxLength={120}
                onChange={(event) => setName(event.target.value)}
              />
            </WaField>
          </div>

          <p className="-mt-[6px] text-[11.5px] text-textItemBlur">
            Include country code (E.164), e.g. <code>+919876543210</code> or{' '}
            <code>+15551381302</code>.
          </p>

          <div className="grid grid-cols-2 gap-[6px] rounded-[14px] border border-newBorder bg-newBgColor p-[5px]">
            {(['text', 'template'] as const).map((item) => {
              const active = mode === item;
              return (
                <button
                  key={item}
                  type="button"
                  disabled={submitting}
                  onClick={() => {
                    setMode(item);
                    setError('');
                  }}
                  className={clsx(
                    'rounded-[10px] py-[8px] px-[12px] text-[12.5px] font-[700] transition-all cursor-pointer',
                    active
                      ? 'bg-gradient-to-r from-[#10B981] to-[#059669] text-white shadow-xs'
                      : 'text-textItemBlur hover:text-btnText'
                  )}
                >
                  {item === 'text' ? 'Direct Text Message' : 'Approved Template'}
                </button>
              );
            })}
          </div>

          {mode === 'text' ? (
            <div className="space-y-[10px]">
              <WaField label="Message text">
                <textarea
                  rows={4}
                  className={waFieldClass}
                  value={text}
                  disabled={submitting}
                  placeholder="Write your WhatsApp message…"
                  maxLength={4096}
                  onChange={(event) => setText(event.target.value)}
                  onKeyDown={(event) => {
                    if ((event.metaKey || event.ctrlKey) && event.key === 'Enter' && text.trim()) {
                      void submit();
                    }
                  }}
                  required
                />
              </WaField>
              <div className="flex flex-wrap items-center justify-between gap-[8px] text-[11.5px] text-textItemBlur">
                <span>Press Ctrl+Enter to send</span>
                <span className="tabular-nums">{text.length} / 4096</span>
              </div>
              <div className="rounded-[12px] border border-emerald-500/20 bg-emerald-500/[0.05] px-[12px] py-[9px] text-[12px] leading-[1.45] text-textItemBlur">
                Meta delivers free-form text if the recipient messaged your business within 24h (or
                in active test sessions). For first-time outreach outside 24h, switch to{' '}
                <button
                  type="button"
                  className="font-[700] text-emerald-700 underline cursor-pointer"
                  onClick={() => setMode('template')}
                >
                  Approved Template
                </button>
                .
              </div>
            </div>
          ) : (
            <div className="space-y-[12px]">
              <WaFeedback loading={templatesLoading} error={templatesError} />
              {!templatesLoading && approvedTemplates.length === 0 ? (
                <p className="rounded-[12px] border border-amber-500/25 bg-amber-500/10 p-[12px] text-[12.5px] font-[600] text-amber-800">
                  No Meta-approved templates found on this number yet. Create/approve one in the
                  Templates tab or switch to Direct Text Message.
                </p>
              ) : (
                <>
                  <WaField label="Approved template">
                    <select
                      className={waFieldClass}
                      value={selectedTemplate?.id ?? ''}
                      onChange={(event) => {
                        setTemplateId(event.target.value);
                        setParams({});
                      }}
                      required
                    >
                      {approvedTemplates.map((item) => (
                        <option key={item.id} value={item.id}>
                          {item.name} &middot; {item.language}
                        </option>
                      ))}
                    </select>
                  </WaField>

                  {selectedTemplate && (
                    <div className="rounded-[14px] border border-emerald-500/20 bg-emerald-500/[0.05] p-[12px]">
                      <p className="mb-[4px] text-[11px] font-[700] uppercase tracking-wider text-emerald-700">
                        Message Preview &middot; {selectedTemplate.language}
                      </p>
                      <p className="whitespace-pre-wrap text-[13px] leading-[1.5] text-btnText">
                        {renderedTemplate || selectedTemplate.name}
                      </p>
                    </div>
                  )}

                  {variables.length > 0 && (
                    <div className="grid gap-[10px] sm:grid-cols-2">
                      {variables.map((variable) => (
                        <WaField key={variable} label={'Variable ' + variable}>
                          <input
                            className={waFieldClass}
                            value={params[variable] ?? ''}
                            disabled={submitting}
                            onChange={(event) =>
                              setParams((prev) => ({ ...prev, [variable]: event.target.value }))
                            }
                            required
                          />
                        </WaField>
                      ))}
                    </div>
                  )}

                  <div className="space-y-[8px] rounded-[14px] border border-newBorder bg-newBgColor p-[12px]">
                    <label className="flex items-center gap-[8px] text-[12.5px] font-[600] text-btnText cursor-pointer">
                      <input
                        type="checkbox"
                        className="accent-[#10B981]"
                        checked={optIn}
                        disabled={submitting}
                        onChange={(event) => setOptIn(event.target.checked)}
                      />
                      <span>Confirm recipient opted in to receive WhatsApp templates</span>
                    </label>
                    {optIn && (
                      <input
                        type="text"
                        className={waFieldClass + ' py-[6px] text-[12px]'}
                        value={consentSource}
                        disabled={submitting}
                        onChange={(event) => setConsentSource(event.target.value)}
                        placeholder="Consent source (e.g. Direct WhatsApp send)"
                        maxLength={200}
                      />
                    )}
                  </div>
                </>
              )}
            </div>
          )}

          <WaFeedback error={error} />

          <div className="flex flex-wrap items-center justify-end gap-[10px] border-t border-newBorder pt-[14px]">
            <WaButton disabled={submitting} onClick={onClose}>
              Cancel
            </WaButton>
            <WaButton
              submit
              variant="brand"
              disabled={
                submitting ||
                !senderId ||
                !recipient.trim() ||
                (mode === 'text' ? !text.trim() : !selectedTemplate || !optIn)
              }
            >
              {submitting ? 'Sending…' : 'Send message'}
            </WaButton>
          </div>
        </form>
      </div>
    </div>
  );
}
