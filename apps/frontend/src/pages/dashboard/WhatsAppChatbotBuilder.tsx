import { useEffect, useState, type ReactNode } from 'react';

type Option = { key: string; label: string; action: 'goto' | 'handoff' | 'end'; target: string | null };
type Step = { id: string; name: string; message: string; options: Option[] };
type Flow = { name: string; trigger: string; start: string; fallback: string; handoff: string; closing: string; steps: Step[] };
type Bot = { draft: Flow | null; enabled: boolean; revision: number; unpublished_changes: boolean };
type Turn = { input: string; reply: string | null; handoff: boolean };
type Props = {
  numberId: string;
  enabled: boolean;
  api: <T>(path: string, method?: string, body?: object) => Promise<T>;
  busy: boolean;
  run: (work: () => Promise<unknown>, message?: string) => Promise<void>;
};

const control = 'w-full rounded-md border border-current/20 bg-transparent px-3 py-2 text-sm';
const button = 'rounded-md border border-current/25 px-3 py-2 text-sm font-medium hover:bg-current/5 disabled:opacity-50';
const card = 'space-y-4 rounded-lg border border-current/20 p-4';

function Field({ label, children }: { label: string; children: ReactNode }) {
  return <label className="grid gap-1.5 text-sm font-medium">{label}{children}</label>;
}

function starter(): Flow {
  const id = crypto.randomUUID();
  return {
    name: 'Customer support',
    trigger: 'menu',
    start: id,
    fallback: 'Please choose one of the options below.',
    handoff: 'I’ve passed your message to our team. Someone will reply here.',
    closing: 'Thanks for contacting us.',
    steps: [{ id, name: 'Welcome', message: 'Hi! How can we help?', options: [{ key: '1', label: 'Talk to our team', action: 'handoff', target: null }] }],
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
    api<Bot>(endpoint).then((result) => {
      if (!active) return;
      setBot(result);
      if (result.draft) setFlow(result.draft);
    }, (failure: unknown) => { if (active) setError(failure instanceof Error ? failure.message : String(failure)); });
    return () => { active = false; };
  }, [api, endpoint]);

  function update(values: Partial<Flow>) {
    setFlow((previous) => ({ ...previous, ...values }));
    setDirty(true);
    setTurns([]);
  }

  function updateStep(id: string, values: Partial<Step>) {
    update({ steps: flow.steps.map((step) => step.id === id ? { ...step, ...values } : step) });
  }

  function removeStep(id: string) {
    const steps = flow.steps.filter((step) => step.id !== id).map((step) => ({
      ...step,
      options: step.options.map((option) => option.target === id ? { ...option, target: null } : option),
    }));
    update({ steps, start: flow.start === id ? steps[0].id : flow.start });
  }

  function updateOption(step: Step, position: number, values: Partial<Option>) {
    updateStep(step.id, { options: step.options.map((option, index) => index === position ? { ...option, ...values } : option) });
  }

  if (error) return <p role="alert" className="text-red-500">{error}</p>;
  if (!bot) return <p role="status">Loading chatbot…</p>;

  return <div className="grid items-start gap-4 lg:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
    <form className="space-y-4" onSubmit={(event) => {
      event.preventDefault();
      void run(async () => {
        const saved = await api<Bot>(endpoint, 'PUT', { flow });
        setBot(saved);
        if (saved.draft) setFlow(saved.draft);
        setDirty(false);
      }, 'Chatbot draft saved.');
    }}>
      <fieldset disabled={busy} className="space-y-4">
        <section className={card}>
          <h2 className="text-lg font-semibold">Chatbot builder</h2>
          <p className="text-sm opacity-75">{bot.enabled ? 'Live · Version ' + bot.revision : bot.revision ? 'Paused · Version ' + bot.revision : 'Unpublished'}
            {dirty ? ' · Unsaved changes' : bot.unpublished_changes && bot.revision > 0 ? ' · Draft changes ready to publish' : ''}</p>
          <div className="grid gap-3 sm:grid-cols-2">
            <Field label="Bot name"><input className={control} maxLength={120} value={flow.name} required onChange={(event) => update({ name: event.target.value })} /></Field>
            <Field label="Start keyword"><input className={control} maxLength={60} value={flow.trigger} required onChange={(event) => update({ trigger: event.target.value })} /></Field>
            <Field label="First step"><select className={control} value={flow.start} onChange={(event) => update({ start: event.target.value })}>
              {flow.steps.map((step) => <option key={step.id} value={step.id}>{step.name || 'Untitled step'}</option>)}
            </select></Field>
          </div>
          <Field label="Unrecognized option reply"><textarea className={control} maxLength={400} required value={flow.fallback} onChange={(event) => update({ fallback: event.target.value })} /></Field>
          <Field label="Human handoff reply"><textarea className={control} maxLength={1000} required value={flow.handoff} onChange={(event) => update({ handoff: event.target.value })} /></Field>
          <Field label="Closing reply"><textarea className={control} maxLength={1000} required value={flow.closing} onChange={(event) => update({ closing: event.target.value })} /></Field>
        </section>

        {flow.steps.map((step, index) => <fieldset className={card} key={step.id}>
          <legend className="px-1 font-medium">Step {index + 1}</legend>
          <Field label="Step name"><input className={control} maxLength={80} value={step.name} required onChange={(event) => updateStep(step.id, { name: event.target.value })} /></Field>
          <Field label="WhatsApp reply"><textarea className={control} maxLength={2500} required value={step.message} onChange={(event) => updateStep(step.id, { message: event.target.value })} /></Field>
          {step.options.map((option, position) => <fieldset className="grid gap-2 rounded-md border border-current/20 p-3 sm:grid-cols-2" key={position}>
            <legend className="px-1 text-sm">Option {position + 1}</legend>
            <Field label="Customer types"><input className={control} value={option.key} pattern="[a-zA-Z0-9_\-]{1,20}" required onChange={(event) => updateOption(step, position, { key: event.target.value })} /></Field>
            <Field label="Option label"><input className={control} maxLength={100} required value={option.label} onChange={(event) => updateOption(step, position, { label: event.target.value })} /></Field>
            <Field label="Action"><select className={control} value={option.action} onChange={(event) => updateOption(step, position, { action: event.target.value as Option['action'], target: null })}>
              <option value="goto">Open another step</option><option value="handoff">Hand off to team</option><option value="end">End conversation</option>
            </select></Field>
            {option.action === 'goto' && <Field label="Next step"><select className={control} required value={option.target ?? ''} onChange={(event) => updateOption(step, position, { target: event.target.value || null })}>
              <option value="">Choose a step</option>
              {flow.steps.map((target) => <option value={target.id} key={target.id}>{target.name || 'Untitled step'}</option>)}
            </select></Field>}
            <div><button type="button" className={button} onClick={() => updateStep(step.id, { options: step.options.filter((_, i) => i !== position) })}>Remove option</button></div>
          </fieldset>)}
          <div className="flex flex-wrap gap-2">
            <button type="button" className={button} disabled={step.options.length >= 8} onClick={() => updateStep(step.id, { options: [...step.options, { key: '', label: '', action: 'end', target: null }] })}>Add option</button>
            <button type="button" className={button} disabled={flow.steps.length === 1} onClick={() => removeStep(step.id)}>Remove step</button>
          </div>
        </fieldset>)}
        <div className="flex flex-wrap gap-2">
          <button type="button" className={button} disabled={flow.steps.length >= 20} onClick={() => update({ steps: [...flow.steps, { id: crypto.randomUUID(), name: '', message: '', options: [] }] })}>Add step</button>
          <button type="submit" className={button} disabled={busy || (!!bot.draft && !dirty)}>Save draft</button>
          <button type="button" className={button} disabled={busy || dirty || !bot.draft || !enabled || (bot.enabled && !bot.unpublished_changes)} onClick={() => void run(async () => {
            setBot(await api<Bot>(endpoint + '/publish', 'POST'));
          }, 'Chatbot published to this WhatsApp number.')}>{bot.revision && !bot.enabled && !bot.unpublished_changes ? 'Resume bot' : 'Publish bot'}</button>
          {bot.enabled && <button type="button" className={button} disabled={busy} onClick={() => void run(async () => {
            setBot(await api<Bot>(endpoint + '/pause', 'POST'));
          }, 'Chatbot paused.')}>Pause bot</button>}
        </div>
        {!enabled && <p className="text-sm opacity-75">Connect this number before publishing.</p>}
      </fieldset>
    </form>
    <section className={card}>
      <div><h2 className="text-lg font-semibold">Test your chatbot</h2><p className="text-sm opacity-75">Try the draft here before sending it live.</p></div>
      <ol aria-live="polite" className="max-h-96 space-y-2 overflow-y-auto whitespace-pre-wrap break-words text-sm">
        {turns.map((turn, index) => <li key={index} className="space-y-1">
          <p className="rounded bg-current/5 p-2"><strong>You</strong> {turn.input}</p>
          <p className="rounded border border-current/15 p-2"><strong>Bot</strong> {turn.reply ?? (turn.handoff ? 'Waiting for the team.' : 'No automated reply.')}</p>
        </li>)}
      </ol>
      <form className="space-y-2" onSubmit={(event) => {
        event.preventDefault();
        if (!input.trim()) return;
        void run(async () => {
          const result = await api<{ turns: Turn[] }>(endpoint + '/preview', 'POST', { flow, inputs: [...turns.map((turn) => turn.input), input] });
          setTurns(result.turns);
          setInput('');
        });
      }}>
        <Field label="Customer message"><input className={control} value={input} required maxLength={4096} placeholder={flow.trigger} onChange={(event) => setInput(event.target.value)} /></Field>
        <div className="flex flex-wrap gap-2">
          <button type="submit" className={button} disabled={busy || turns.length >= 30}>Test reply</button>
          <button type="button" className={button} disabled={busy || !turns.length} onClick={() => setTurns([])}>Reset preview</button>
        </div>
      </form>
    </section>
  </div>;
}
