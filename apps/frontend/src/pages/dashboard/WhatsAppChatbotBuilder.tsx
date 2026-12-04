import { useEffect, useState } from 'react';
import {
  WaBadge,
  WaButton,
  WaField,
  waFieldClass,
  waPanelClass,
  waSubCardClass,
} from '@/components/whatsapp/WhatsAppUI';

type Option = {
  key: string;
  label: string;
  action: 'goto' | 'handoff' | 'end';
  target: string | null;
};
type Step = { id: string; name: string; message: string; options: Option[] };
type Flow = {
  name: string;
  trigger: string;
  start: string;
  fallback: string;
  handoff: string;
  closing: string;
  steps: Step[];
};
type Bot = {
  draft: Flow | null;
  enabled: boolean;
  revision: number;
  unpublished_changes: boolean;
};
type Turn = { input: string; reply: string | null; handoff: boolean };
type Props = {
  numberId: string;
  enabled: boolean;
  api: <T>(path: string, method?: string, body?: object) => Promise<T>;
  busy: boolean;
  run: (work: () => Promise<unknown>, message?: string) => Promise<void>;
};

function starter(): Flow {
  const id = crypto.randomUUID();
  return {
    name: 'Customer support',
    trigger: 'menu',
    start: id,
    fallback: 'Please choose one of the options below.',
    handoff: 'I’ve passed your message to our team. Someone will reply here.',
    closing: 'Thanks for contacting us.',
    steps: [
      {
        id,
        name: 'Welcome',
        message: 'Hi! How can we help?',
        options: [{ key: '1', label: 'Talk to our team', action: 'handoff', target: null }],
      },
    ],
  };
}

export default function WhatsAppChatbotBuilder({ numberId, enabled, api, busy, run }: Props) {
  const endpoint = '/numbers/' + numberId + '/chatbot';
  const [flow, setFlow] = useState<Flow>(starter);
  const [bot, setBot] = useState<Bot>();
  const [error, setError] = useState('');
  const [dirty, setDirty] = useState(false);
  const [turns, setTurns] = useState<Turn[]>([]);
  const [input, setInput] = useState('');

  useEffect(() => {
    let active = true;
    api<Bot>(endpoint).then(
      (result) => {
        if (!active) return;
        setBot(result);
        if (result.draft) setFlow(result.draft);
      },
      (failure: unknown) => {
        if (active) setError(failure instanceof Error ? failure.message : String(failure));
      }
    );
    return () => {
      active = false;
    };
  }, [api, endpoint]);

  function update(values: Partial<Flow>) {
    setFlow((previous) => ({ ...previous, ...values }));
    setDirty(true);
    setTurns([]);
  }

  function updateStep(id: string, values: Partial<Step>) {
    update({
      steps: flow.steps.map((step) => (step.id === id ? { ...step, ...values } : step)),
    });
  }

  function removeStep(id: string) {
    const steps = flow.steps
      .filter((step) => step.id !== id)
      .map((step) => ({
        ...step,
        options: step.options.map((option) =>
          option.target === id ? { ...option, target: null } : option
        ),
      }));
    update({ steps, start: flow.start === id ? steps[0].id : flow.start });
  }

  function updateOption(step: Step, position: number, values: Partial<Option>) {
    updateStep(step.id, {
      options: step.options.map((option, index) =>
        index === position ? { ...option, ...values } : option
      ),
    });
  }

  if (error) {
    return (
      <p
        role="alert"
        className="rounded-[14px] border border-rose-500/25 bg-rose-500/10 p-[14px] text-[13px] font-[600] text-rose-700"
      >
        {error}
      </p>
    );
  }

  if (!bot) {
    return (
      <div role="status" className={waPanelClass + ' flex items-center gap-[10px]'}>
        <span className="h-[16px] w-[16px] animate-spin rounded-full border-2 border-[#10B981] border-t-transparent" />
        <span className="text-[13.5px] font-[500] text-textItemBlur">Loading chatbot…</span>
      </div>
    );
  }

  return (
    <div className="grid items-start gap-[20px] lg:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
      {/* Left: Flow Builder */}
      <form
        className="space-y-[18px]"
        onSubmit={(event) => {
          event.preventDefault();
          void run(async () => {
            const saved = await api<Bot>(endpoint, 'PUT', { flow });
            setBot(saved);
            if (saved.draft) setFlow(saved.draft);
            setDirty(false);
          }, 'Chatbot draft saved.');
        }}
      >
        <fieldset disabled={busy} className="space-y-[18px]">
          <section className={waPanelClass + ' space-y-[16px]'}>
            <div className="flex flex-wrap items-start justify-between gap-[10px] border-b border-newBorder pb-[12px]">
              <div>
                <h2 className="text-[18px] font-[800] text-btnText">Chatbot builder</h2>
                <p className="text-[12.5px] text-textItemBlur mt-[2px]">
                  {dirty
                    ? 'Unsaved draft edits'
                    : bot.unpublished_changes && bot.revision > 0
                    ? 'Draft changes ready to publish'
                    : 'Configure trigger keyword, steps, and handoff rules.'}
                </p>
              </div>
              <WaBadge
                tone={bot.enabled ? 'emerald' : bot.revision ? 'amber' : 'neutral'}
                pulse={bot.enabled}
              >
                {bot.enabled
                  ? 'Live · v' + bot.revision
                  : bot.revision
                  ? 'Paused · v' + bot.revision
                  : 'Unpublished'}
              </WaBadge>
            </div>

            <div className="grid gap-[14px] sm:grid-cols-2">
              <WaField label="Bot name">
                <input
                  className={waFieldClass}
                  maxLength={120}
                  value={flow.name}
                  required
                  onChange={(event) => update({ name: event.target.value })}
                />
              </WaField>
              <WaField label="Start keyword">
                <input
                  className={waFieldClass}
                  maxLength={60}
                  value={flow.trigger}
                  required
                  onChange={(event) => update({ trigger: event.target.value })}
                />
              </WaField>
              <WaField label="First step">
                <select
                  className={waFieldClass}
                  value={flow.start}
                  onChange={(event) => update({ start: event.target.value })}
                >
                  {flow.steps.map((step) => (
                    <option key={step.id} value={step.id}>
                      {step.name || 'Untitled step'}
                    </option>
                  ))}
                </select>
              </WaField>
            </div>

            <WaField label="Unrecognized option reply">
              <textarea
                className={waFieldClass}
                maxLength={400}
                required
                value={flow.fallback}
                onChange={(event) => update({ fallback: event.target.value })}
              />
            </WaField>
            <WaField label="Human handoff reply">
              <textarea
                className={waFieldClass}
                maxLength={1000}
                required
                value={flow.handoff}
                onChange={(event) => update({ handoff: event.target.value })}
              />
            </WaField>
            <WaField label="Closing reply">
              <textarea
                className={waFieldClass}
                maxLength={1000}
                required
                value={flow.closing}
                onChange={(event) => update({ closing: event.target.value })}
              />
            </WaField>
          </section>

          {flow.steps.map((step, index) => (
            <fieldset key={step.id} className={waPanelClass + ' wa-card-hover space-y-[14px]'}>
              <legend className="rounded-full border border-emerald-500/25 bg-emerald-500/10 px-[12px] py-[2px] text-[11px] font-[700] uppercase tracking-[0.06em] text-emerald-700">
                Step {index + 1}
              </legend>

              <WaField label="Step name">
                <input
                  className={waFieldClass}
                  maxLength={80}
                  value={step.name}
                  required
                  onChange={(event) => updateStep(step.id, { name: event.target.value })}
                />
              </WaField>
              <WaField label="WhatsApp reply">
                <textarea
                  className={waFieldClass}
                  maxLength={2500}
                  required
                  value={step.message}
                  onChange={(event) => updateStep(step.id, { message: event.target.value })}
                />
              </WaField>

              {step.options.map((option, position) => (
                <fieldset
                  key={position}
                  className={waSubCardClass + ' grid gap-[12px] sm:grid-cols-2'}
                >
                  <legend className="px-[6px] text-[11px] font-[700] uppercase tracking-[0.05em] text-textItemBlur">
                    Option {position + 1}
                  </legend>
                  <WaField label="Customer types">
                    <input
                      className={waFieldClass}
                      value={option.key}
                      pattern="[a-zA-Z0-9_\-]{1,20}"
                      required
                      onChange={(event) =>
                        updateOption(step, position, { key: event.target.value })
                      }
                    />
                  </WaField>
                  <WaField label="Option label">
                    <input
                      className={waFieldClass}
                      maxLength={100}
                      required
                      value={option.label}
                      onChange={(event) =>
                        updateOption(step, position, { label: event.target.value })
                      }
                    />
                  </WaField>
                  <WaField label="Action">
                    <select
                      className={waFieldClass}
                      value={option.action}
                      onChange={(event) =>
                        updateOption(step, position, {
                          action: event.target.value as Option['action'],
                          target: null,
                        })
                      }
                    >
                      <option value="goto">Open another step</option>
                      <option value="handoff">Hand off to team</option>
                      <option value="end">End conversation</option>
                    </select>
                  </WaField>
                  {option.action === 'goto' && (
                    <WaField label="Next step">
                      <select
                        className={waFieldClass}
                        required
                        value={option.target ?? ''}
                        onChange={(event) =>
                          updateOption(step, position, { target: event.target.value || null })
                        }
                      >
                        <option value="">Choose a step</option>
                        {flow.steps.map((target) => (
                          <option value={target.id} key={target.id}>
                            {target.name || 'Untitled step'}
                          </option>
                        ))}
                      </select>
                    </WaField>
                  )}
                  <div className="sm:col-span-2">
                    <WaButton
                      onClick={() =>
                        updateStep(step.id, {
                          options: step.options.filter((_, i) => i !== position),
                        })
                      }
                    >
                      Remove option
                    </WaButton>
                  </div>
                </fieldset>
              ))}

              <div className="flex flex-wrap gap-[8px]">
                <WaButton
                  disabled={step.options.length >= 8}
                  onClick={() =>
                    updateStep(step.id, {
                      options: [
                        ...step.options,
                        { key: '', label: '', action: 'end', target: null },
                      ],
                    })
                  }
                >
                  + Add option
                </WaButton>
                <WaButton
                  disabled={flow.steps.length === 1}
                  onClick={() => removeStep(step.id)}
                >
                  Remove step
                </WaButton>
              </div>
            </fieldset>
          ))}

          <div className="flex flex-wrap gap-[8px]">
            <WaButton
              disabled={flow.steps.length >= 20}
              onClick={() =>
                update({
                  steps: [
                    ...flow.steps,
                    { id: crypto.randomUUID(), name: '', message: '', options: [] },
                  ],
                })
              }
            >
              + Add step
            </WaButton>
            <WaButton submit variant="secondary" disabled={busy || (!!bot.draft && !dirty)}>
              Save draft
            </WaButton>
            <WaButton
              variant="primary"
              disabled={
                busy ||
                dirty ||
                !bot.draft ||
                !enabled ||
                (bot.enabled && !bot.unpublished_changes)
              }
              onClick={() =>
                void run(async () => {
                  setBot(await api<Bot>(endpoint + '/publish', 'POST'));
                }, 'Chatbot published to this WhatsApp number.')
              }
            >
              {bot.revision && !bot.enabled && !bot.unpublished_changes
                ? 'Resume bot'
                : 'Publish bot'}
            </WaButton>
            {bot.enabled && (
              <WaButton
                disabled={busy}
                onClick={() =>
                  void run(async () => {
                    setBot(await api<Bot>(endpoint + '/pause', 'POST'));
                  }, 'Chatbot paused.')
                }
              >
                Pause bot
              </WaButton>
            )}
          </div>
          {!enabled && (
            <p className="text-[12.5px] font-[500] text-textItemBlur">
              Connect this number before publishing.
            </p>
          )}
        </fieldset>
      </form>

      {/* Right: Interactive Mobile WhatsApp Simulator */}
      <section className="wa-enter sticky top-[24px] overflow-hidden rounded-[24px] border border-newBorder bg-newBgColorInner shadow-[0_14px_38px_-18px_rgba(20,20,23,0.16)]">
        <div className="bg-[#141417] px-[20px] py-[16px] text-white flex items-center justify-between gap-[10px]">
          <div className="flex items-center gap-[10px]">
            <div className="flex h-[34px] w-[34px] items-center justify-center rounded-full bg-[#25D366] text-white text-[13px] font-[800]">
              WA
            </div>
            <div>
              <h2 className="text-[15px] font-[800]">Test your chatbot</h2>
              <p className="text-[11.5px] text-white/65">Try the draft before sending it live</p>
            </div>
          </div>
          <WaBadge tone="emerald" pulse>
            Simulator
          </WaBadge>
        </div>

        <div className="p-[18px] space-y-[14px]">
          <ol
            aria-live="polite"
            className="min-h-[220px] max-h-96 space-y-[10px] overflow-y-auto rounded-[16px] border border-newBorder bg-newBgColor p-[14px] whitespace-pre-wrap break-words text-[13px]"
          >
            {turns.length === 0 && (
              <li className="py-[56px] text-center text-[12.5px] text-textItemBlur">
                Send <code>{flow.trigger}</code> below to test your flow interactively.
              </li>
            )}
            {turns.map((turn, index) => (
              <li key={index} className="wa-pop space-y-[6px]">
                <div className="ml-auto w-fit max-w-[85%] rounded-[14px] bg-emerald-500/[0.14] border border-emerald-500/25 px-[12px] py-[8px] text-btnText">
                  <div className="text-[10px] font-[700] uppercase text-emerald-700">You</div>
                  <div>{turn.input}</div>
                </div>
                <div className="mr-auto w-fit max-w-[85%] rounded-[14px] bg-newBgColorInner border border-newBorder px-[12px] py-[8px] text-btnText shadow-xs">
                  <div className="text-[10px] font-[700] uppercase text-textItemBlur">Bot</div>
                  <div>
                    {turn.reply ??
                      (turn.handoff ? 'Waiting for the team.' : 'No automated reply.')}
                  </div>
                </div>
              </li>
            ))}
          </ol>

          <form
            className="space-y-[10px]"
            onSubmit={(event) => {
              event.preventDefault();
              if (!input.trim()) return;
              void run(async () => {
                const result = await api<{ turns: Turn[] }>(endpoint + '/preview', 'POST', {
                  flow,
                  inputs: [...turns.map((turn) => turn.input), input],
                });
                setTurns(result.turns);
                setInput('');
              });
            }}
          >
            <WaField label="Customer message">
              <input
                className={waFieldClass}
                value={input}
                required
                maxLength={4096}
                placeholder={flow.trigger}
                onChange={(event) => setInput(event.target.value)}
              />
            </WaField>
            <div className="flex flex-wrap gap-[8px]">
              <WaButton submit variant="primary" disabled={busy || turns.length >= 30}>
                Test reply
              </WaButton>
              <WaButton
                disabled={busy || !turns.length}
                onClick={() => setTurns([])}
              >
                Reset preview
              </WaButton>
            </div>
          </form>
        </div>
      </section>
    </div>
  );
}
