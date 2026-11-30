import { FC, useCallback, useMemo, useState } from 'react';
import useSWR from 'swr';
import { useFetch } from '@gitroom/helpers/utils/custom.fetch';
import { useToaster } from '@gitroom/react/toaster/toaster';

export interface CalendarAccount {
  id: string;
  email: string;
}

interface CalendarEvent {
  id: string;
  summary: string;
  description: string;
  location: string;
  all_day: boolean;
  start: string;
  end: string;
  reminder_minutes: number | null;
  html_link?: string;
  managed: boolean;
}

interface EventForm {
  summary: string;
  description: string;
  location: string;
  all_day: boolean;
  start: string;
  end: string;
  reminder: string;
}

const REMINDER_OPTIONS = [
  { value: '', label: 'Calendar default' },
  { value: '0', label: 'At start time' },
  { value: '5', label: '5 minutes before' },
  { value: '10', label: '10 minutes before' },
  { value: '15', label: '15 minutes before' },
  { value: '30', label: '30 minutes before' },
  { value: '60', label: '1 hour before' },
  { value: '1440', label: '1 day before' },
];

const inputClass =
  'h-[40px] px-[12px] rounded-[12px] border border-newBorder bg-newBgColor text-[13px] text-btnText outline-none focus:border-[#FF5B1F]';

/** ISO date-time to the value of a datetime-local input, in the browser's time zone. */
const toLocalInput = (iso: string) => {
  const date = new Date(iso);
  return new Date(date.getTime() - date.getTimezoneOffset() * 60000).toISOString().slice(0, 16);
};

const emptyForm = (): EventForm => {
  const start = new Date();
  start.setMinutes(0, 0, 0);
  start.setHours(start.getHours() + 1);
  const end = new Date(start.getTime() + 60 * 60000);
  return {
    summary: '',
    description: '',
    location: '',
    all_day: false,
    start: toLocalInput(start.toISOString()),
    end: toLocalInput(end.toISOString()),
    reminder: '15',
  };
};

const formFromEvent = (event: CalendarEvent): EventForm => ({
  summary: event.summary,
  description: event.description,
  location: event.location,
  all_day: event.all_day,
  start: event.all_day ? event.start : toLocalInput(event.start),
  end: event.all_day ? event.end : toLocalInput(event.end),
  reminder: event.reminder_minutes === null ? '' : String(event.reminder_minutes),
});

const useCalendarEvents = (accountId: string) => {
  const fetchApi = useFetch();
  const load = useCallback(async () => {
    const res = await fetchApi(`/google-workspace/accounts/${accountId}/events`);
    const body = await res.json();
    if (!res.ok) {
      throw new Error(body.message || 'Failed to load calendar events');
    }
    return body as { events: CalendarEvent[] };
  }, [fetchApi, accountId]);

  return useSWR<{ events: CalendarEvent[] }>(
    accountId ? `google-calendar-events-${accountId}` : null,
    load
  );
};

const formatTime = (event: CalendarEvent) => {
  if (event.all_day) {
    return event.start === event.end ? 'All day' : `All day, until ${event.end}`;
  }
  const options: Intl.DateTimeFormatOptions = { hour: '2-digit', minute: '2-digit' };
  return `${new Date(event.start).toLocaleTimeString([], options)} - ${new Date(
    event.end
  ).toLocaleTimeString([], options)}`;
};

const dayKey = (event: CalendarEvent) =>
  event.all_day ? event.start : toLocalInput(event.start).slice(0, 10);

export const GoogleCalendarEvents: FC<{ accounts: CalendarAccount[] }> = ({ accounts }) => {
  const fetchApi = useFetch();
  const toaster = useToaster();
  const [accountId, setAccountId] = useState(accounts[0]?.id || '');
  const activeId = accounts.some((a) => a.id === accountId) ? accountId : accounts[0]?.id || '';
  const { data, error, isLoading, mutate } = useCalendarEvents(activeId);

  const [formOpen, setFormOpen] = useState(false);
  const [editingId, setEditingId] = useState<string | null>(null);
  const [form, setForm] = useState<EventForm>(emptyForm);
  const [saving, setSaving] = useState(false);

  const grouped = useMemo(() => {
    const groups: { day: string; events: CalendarEvent[] }[] = [];
    for (const event of data?.events || []) {
      const day = dayKey(event);
      const last = groups[groups.length - 1];
      if (last && last.day === day) {
        last.events.push(event);
      } else {
        groups.push({ day, events: [event] });
      }
    }
    return groups;
  }, [data]);

  const openCreate = () => {
    setEditingId(null);
    setForm(emptyForm());
    setFormOpen(true);
  };

  const openEdit = (event: CalendarEvent) => {
    setEditingId(event.id);
    setForm(formFromEvent(event));
    setFormOpen(true);
  };

  const setField = <K extends keyof EventForm>(key: K, value: EventForm[K]) =>
    setForm((current) => ({ ...current, [key]: value }));

  const toggleAllDay = (allDay: boolean) =>
    setForm((current) => ({
      ...current,
      all_day: allDay,
      start: allDay ? current.start.slice(0, 10) : `${current.start.slice(0, 10)}T09:00`,
      end: allDay ? current.end.slice(0, 10) : `${current.end.slice(0, 10)}T10:00`,
    }));

  const handleSave = async (e: React.FormEvent) => {
    e.preventDefault();
    if (form.end < form.start) {
      toaster.show('The event must end after it starts', 'warning');
      return;
    }
    setSaving(true);
    try {
      const payload = {
        summary: form.summary,
        description: form.description,
        location: form.location,
        all_day: form.all_day,
        start: form.all_day ? form.start : new Date(form.start).toISOString(),
        end: form.all_day ? form.end : new Date(form.end).toISOString(),
        time_zone: Intl.DateTimeFormat().resolvedOptions().timeZone,
        reminder_minutes: form.reminder === '' ? null : Number(form.reminder),
      };
      const res = await fetchApi(
        editingId
          ? `/google-workspace/accounts/${activeId}/events/${editingId}`
          : `/google-workspace/accounts/${activeId}/events`,
        { method: editingId ? 'PUT' : 'POST', body: JSON.stringify(payload) }
      );
      const body = await res.json();
      if (!res.ok) {
        toaster.show(body.message || 'Failed to save the event', 'warning');
        return;
      }
      toaster.show(editingId ? 'Event updated in Google Calendar' : 'Event added to Google Calendar', 'success');
      setFormOpen(false);
      await mutate();
    } finally {
      setSaving(false);
    }
  };

  const handleDelete = async (event: CalendarEvent) => {
    if (!window.confirm(`Delete "${event.summary}" from Google Calendar?`)) return;
    const res = await fetchApi(`/google-workspace/accounts/${activeId}/events/${event.id}`, {
      method: 'DELETE',
    });
    if (!res.ok) {
      const body = await res.json();
      toaster.show(body.message || 'Failed to delete the event', 'warning');
      return;
    }
    toaster.show('Event deleted', 'success');
    await mutate();
  };

  if (!activeId) {
    return null;
  }

  return (
    <div className="bg-newBgColorInner border border-newBorder rounded-[20px] p-[20px] shadow-card flex flex-col gap-[14px]">
      <div className="flex flex-wrap items-center justify-between gap-[12px]">
        <div>
          <h2 className="text-[17px] font-[700] text-btnText">Google Calendar events</h2>
          <p className="text-[12px] text-textItemBlur mt-[2px]">Next 30 days on your connected calendar.</p>
        </div>
        <div className="flex items-center gap-[8px] flex-wrap">
          {accounts.length > 1 && (
            <select
              value={activeId}
              onChange={(e) => setAccountId(e.target.value)}
              className={inputClass}
            >
              {accounts.map((a) => (
                <option key={a.id} value={a.id}>
                  {a.email}
                </option>
              ))}
            </select>
          )}
          <button
            type="button"
            onClick={openCreate}
            className="px-[18px] h-[40px] rounded-full bg-[#FF5B1F] hover:bg-[#E84B14] text-white text-[13px] font-[600] transition-colors cursor-pointer"
          >
            + New event
          </button>
        </div>
      </div>

      {isLoading ? (
        <div className="flex items-center justify-center p-[32px]">
          <div className="w-8 h-8 border-4 border-[#FF5B1F] border-t-transparent rounded-full animate-spin" />
        </div>
      ) : error ? (
        <div className="text-[12px] text-red-500 bg-red-500/10 border border-red-500/20 rounded-[10px] px-[12px] py-[8px]">
          {error.message}
        </div>
      ) : grouped.length === 0 ? (
        <div className="text-[13px] text-textItemBlur text-center p-[24px]">
          No events in the next 30 days.
        </div>
      ) : (
        <div className="flex flex-col gap-[14px]">
          {grouped.map((group) => (
            <div key={group.day} className="flex flex-col gap-[6px]">
              <div className="text-[12px] font-[700] text-textItemBlur uppercase">
                {new Date(`${group.day}T00:00:00`).toLocaleDateString([], {
                  weekday: 'short',
                  day: 'numeric',
                  month: 'short',
                  year: 'numeric',
                })}
              </div>
              {group.events.map((event) => (
                <div
                  key={event.id}
                  className="flex flex-wrap items-center justify-between gap-[10px] bg-newBgColor border border-newBorder rounded-[12px] px-[14px] py-[10px]"
                >
                  <div className="min-w-0 flex-1">
                    <div className="flex items-center gap-[8px]">
                      <span className="text-[13px] font-[600] text-btnText truncate">{event.summary}</span>
                      {event.managed && (
                        <span className="text-[11px] font-[600] text-[#FF5B1F] bg-boxFocused rounded-full px-[8px] py-[2px]">
                          Scheduled post
                        </span>
                      )}
                    </div>
                    <div className="text-[12px] text-textItemBlur truncate">
                      {formatTime(event)}
                      {event.location ? ` · ${event.location}` : ''}
                      {event.reminder_minutes !== null ? ` · reminder ${event.reminder_minutes} min before` : ''}
                    </div>
                  </div>
                  <div className="flex items-center gap-[10px] text-[12px] font-[600]">
                    {event.html_link && (
                      <a
                        href={event.html_link}
                        target="_blank"
                        rel="noopener noreferrer"
                        className="text-[#FF5B1F] hover:underline"
                      >
                        Open ↗
                      </a>
                    )}
                    {!event.managed && (
                      <>
                        <button
                          type="button"
                          onClick={() => openEdit(event)}
                          className="text-btnText hover:text-[#FF5B1F] cursor-pointer"
                        >
                          Edit
                        </button>
                        <button
                          type="button"
                          onClick={() => handleDelete(event)}
                          className="text-textItemBlur hover:text-red-500 cursor-pointer"
                        >
                          Delete
                        </button>
                      </>
                    )}
                  </div>
                </div>
              ))}
            </div>
          ))}
        </div>
      )}

      {formOpen && (
        <div className="fixed inset-0 z-[200] bg-black/40 backdrop-blur-sm flex items-center justify-center p-[16px]">
          <form
            onSubmit={handleSave}
            className="bg-newBgColorInner border border-newBorder rounded-[24px] p-[24px] w-full max-w-[520px] shadow-card flex flex-col gap-[14px]"
          >
            <div className="flex items-center justify-between">
              <h3 className="text-[17px] font-[700] text-btnText">
                {editingId ? 'Edit event' : 'New Google Calendar event'}
              </h3>
              <button
                type="button"
                onClick={() => setFormOpen(false)}
                className="text-textItemBlur hover:text-btnText text-[18px] cursor-pointer"
              >
                ×
              </button>
            </div>
            <input
              type="text"
              value={form.summary}
              onChange={(e) => setField('summary', e.target.value)}
              placeholder="Title"
              maxLength={1024}
              className={inputClass}
              required
            />
            <label className="flex items-center gap-[8px] text-[13px] text-btnText cursor-pointer">
              <input
                type="checkbox"
                checked={form.all_day}
                onChange={(e) => toggleAllDay(e.target.checked)}
              />
              All day
            </label>
            <div className="grid grid-cols-2 gap-[10px]">
              <label className="flex flex-col gap-[4px] text-[12px] text-textItemBlur">
                Start
                <input
                  type={form.all_day ? 'date' : 'datetime-local'}
                  value={form.start}
                  onChange={(e) => setField('start', e.target.value)}
                  className={inputClass}
                  required
                />
              </label>
              <label className="flex flex-col gap-[4px] text-[12px] text-textItemBlur">
                End
                <input
                  type={form.all_day ? 'date' : 'datetime-local'}
                  value={form.end}
                  onChange={(e) => setField('end', e.target.value)}
                  className={inputClass}
                  required
                />
              </label>
            </div>
            <input
              type="text"
              value={form.location}
              onChange={(e) => setField('location', e.target.value)}
              placeholder="Location (optional)"
              maxLength={1024}
              className={inputClass}
            />
            <textarea
              value={form.description}
              onChange={(e) => setField('description', e.target.value)}
              placeholder="Description (optional)"
              rows={4}
              maxLength={8000}
              className="p-[12px] rounded-[12px] border border-newBorder bg-newBgColor text-[13px] text-btnText resize-y outline-none focus:border-[#FF5B1F]"
            />
            <label className="flex flex-col gap-[4px] text-[12px] text-textItemBlur">
              Reminder (popup + email)
              <select
                value={form.reminder}
                onChange={(e) => setField('reminder', e.target.value)}
                className={inputClass}
              >
                {REMINDER_OPTIONS.map((option) => (
                  <option key={option.value} value={option.value}>
                    {option.label}
                  </option>
                ))}
              </select>
            </label>
            <div className="flex justify-end gap-[10px]">
              <button
                type="button"
                onClick={() => setFormOpen(false)}
                className="px-[16px] h-[40px] rounded-full border border-newBorder text-[13px] font-[600] text-btnText cursor-pointer"
              >
                Cancel
              </button>
              <button
                type="submit"
                disabled={saving}
                className="px-[20px] h-[40px] rounded-full bg-[#FF5B1F] text-white text-[13px] font-[600] cursor-pointer disabled:opacity-50"
              >
                {saving ? 'Saving...' : editingId ? 'Save changes' : 'Add to calendar'}
              </button>
            </div>
          </form>
        </div>
      )}
    </div>
  );
};
