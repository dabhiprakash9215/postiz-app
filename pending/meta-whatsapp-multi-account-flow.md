# Meta WhatsApp Business integration

**Status:** Core implementation available. Additional features and live Meta verification are pending.  
**Product:** Socialite workspace and admin console

## Run and verify the current implementation

1. Run `php artisan migrate` from `apps/laravel-backend` using the target environment's database configuration. This creates the WhatsApp integration and chatbot tables.
2. Open **WhatsApp Business → Connections** from the React workspace dashboard. Enter the WABA ID, access token, and Meta App Secret. Use **Find numbers** and select the senders you want to connect.
3. Set the backend's `APP_URL` to its public HTTPS base URL. Copy the generated callback URL and verify token into the Meta app's WhatsApp configuration. Subscribe to the `messages` webhook field and ensure the app is subscribed to every connected WABA. Accounts configured with the same Meta app in a workspace share a callback.
4. Add an opted-in test recipient under **Contacts**. Open **Templates → Send a test message**, select an approved template, and send it. Ask the recipient to reply, then confirm the incoming message and delivery status in **Inbox**.
5. Run the Laravel backend scheduler every minute for campaigns. To run a batch manually, use `php artisan whatsapp:send-due` from the backend. The orchestrator scheduler belongs to a separate Laravel application.
6. Open **Admin → Connected Channels → WhatsApp Business** to see account and number health, recent failed or uncertain sends, and campaign backlog.

The current implementation includes manual account and number management, per-number agent access, signed webhook intake, text and attachment replies, assignments and internal notes, consent records, live template listing, basic template submission, scheduled campaigns, keyword replies, a rule-based chatbot builder, and delivery and billable-message counts. Campaigns support approved templates with shared body variables. Basic template submission supports static Marketing and Utility text.

Pending work includes Embedded Signup, workspace-to-workspace sender transfers, advanced template components and campaign personalization, consent import and tags, event-triggered outbound automation, and Meta billing reconciliation. Advanced integrations listed below remain future phases.

## Goal

Workspace owners can connect their own Meta WhatsApp Business Accounts (WABAs), select one or more Cloud API phone numbers from each account, and use those numbers for support, templates, campaigns, and automated notifications inside Socialite. A workspace can connect multiple WABAs from the first release.

## Navigation and access

| Location | Purpose |
| --- | --- |
| Workspace → Connected Channels → WhatsApp Business | Connect accounts, add numbers, test and manage connections |
| Workspace → WhatsApp → Inbox, Contacts, Templates | Handle conversations, consent, and message templates |
| Workspace → WhatsApp → Campaigns, Automations, Analytics | Schedule sends, configure triggers, and review performance and usage |
| Admin → Connected Channels, Error Logs, Queue Monitor, Billing & Revenue | Monitor workspace connections, delivery errors, job health, and usage |

Workspace owners manage connections, credentials, and team access. Managers handle templates and campaigns within their permissions. Agents can view and reply through the numbers assigned to their team. The backend enforces workspace membership and number access for every request. Super admins can see operational metadata in the admin console. Credentials are never included in console responses.

## 1. Connect a Meta account and select numbers

1. The workspace owner opens **Connected Channels → Add Channel → WhatsApp Business → Connect manually**.
2. The owner enters the **WABA ID**, an authorized **Meta access token**, the Meta app's **App Secret**, and an internal account label. Socialite fetches available numbers from Meta so the owner can select them by display number. The **Phone Number ID** is the identifier saved for each selection.
3. The backend verifies access to the WABA, checks the required WhatsApp management and messaging permissions, and verifies that every chosen phone number belongs to that WABA. It shows actionable errors for invalid credentials, missing access, or unavailable numbers.
4. The owner selects one or more numbers, optionally gives each a label such as **Sales India**, and assigns the teams that may use them.
5. Socialite saves the account and selected numbers, encrypts credentials on the backend, and opens webhook setup. The account stays in **Setup required** until the owner finishes setup. The owner can safely resume or retry a partial setup.
6. **Add another account** repeats the flow under the same workspace. **Add phone number** lists available numbers on that account using its existing credentials. Repeating a connection request does not create duplicate records. A phone number already active in another workspace requires an explicit transfer so inbound messages have one destination.

Manual connection is the first release. A later **Connect with Meta** button can use Embedded Signup and attach the authorized WABA and numbers to the same connection model. [Meta platform overview and onboarding](https://developers.facebook.com/documentation/business-messaging/whatsapp/overview/) · [Meta phone number reference](https://developers.facebook.com/docs/graph-api/reference/whats-app-business-account/phone_numbers/)

## 2. Activate webhooks and test the connection

1. Socialite shows the webhook callback URL and generated verify token. It uses the encrypted App Secret provided during connection to verify signed events. Keep secrets out of logs and mask credentials in the UI.
2. The owner configures the callback on the Meta app. Subscribe the app to the WABA and enable the message webhook field for inbound messages and status updates. Show which setup checks have passed and which need attention.
3. The owner picks a connected sender number, an approved template, and an authorized test recipient. Show **Submitted**, **Delivered**, or **Failed** based on the Meta response and subsequent events. Ask the test recipient to reply and verify that the message arrives in the expected workspace inbox.
4. Show **Account access**, **Webhook verification**, **Last inbound event**, and **Last test delivery** separately so sending and receiving issues can be diagnosed independently.

Verify webhook signatures against the raw request body before processing. Resolve the workspace and sender using the verified event's WABA and Phone Number ID. Process events idempotently so retries do not duplicate messages or regress delivery state. [Meta webhooks guide](https://developers.facebook.com/docs/graph-api/webhooks/getting-started/)

## 3. Use WhatsApp inside Socialite

| Screen | User flow and sender rules |
| --- | --- |
| **Inbox** | Open **All Numbers** or filter by account, number, team, assignee, and status. Each conversation shows its receiving number. Replies use that number automatically. The same customer messaging two business numbers creates two distinct conversation threads. Support text, media, assignment, notes, and open/resolved status. |
| **Contacts** | Add or import contacts, deduplicate within the workspace, and manage tags. Record the source, timestamp, and scope of opt-in. Apply opt-outs at send time according to their scope. Importing a contact does not grant consent. |
| **Templates** | Select a WABA to sync or create templates. Support Marketing, Utility, and Authentication categories, languages, variables, previews, and Meta approval status. A selected sender can use approved templates from its own WABA. |
| **Campaigns** | Choose the sender number, choose a template from its WABA, select an opted-in audience, preview variables, test send, and schedule. Persist the sender and template with the campaign. Recheck connection, approval, and consent when each send runs. Show recipient-level delivery and failure reasons. |
| **Automations** | Choose a sender for outbound workflows such as order updates and reminders. For inbound workflows such as greetings and keyword routing, use the receiving number and offer agent handoff. Pause affected rules if their number becomes unavailable. |
| **Chatbots** | Build, preview, publish, and pause a separate reply flow for each connected number. Customers start the bot with a keyword and navigate its text menus in WhatsApp. |
| **Analytics & Usage** | Show workspace totals and breakdowns by WABA, number, and campaign. Include submitted, delivered, read, failed, replies, and estimated Meta cost. Label estimates and use recipient market, category, and applicable billing rules. |

The Inbox shows the 24-hour customer service window calculated from the last inbound message. For business-initiated messages and messages outside the window, the composer requires an approved template. Scheduled sends and automations enforce the same rules on the backend. [WhatsApp Business Messaging Policy](https://business.whatsapp.com/policy/) · [WhatsApp pricing](https://business.whatsapp.com/products/platform-pricing)

### Create and publish a chatbot

1. Open **WhatsApp Business → Chatbots** and select a business number. Each number has its own draft and published bot.
2. Name the bot and set a start keyword such as `menu`. Choose the first step and add customer-facing messages. Each menu option can open another step, send the conversation to the team, or finish the flow.
3. Set a fallback message, a handoff confirmation, and a closing reply. Test the draft by sending sample inputs in **Test your chatbot**. The simulator uses the same reply logic as the published bot.
4. Save the draft, then choose **Publish bot**. Draft edits take effect after publishing. To stop new bot replies on that number, choose **Pause bot**.
5. Send the start keyword to the connected business number from a test WhatsApp account. Verify a menu choice, the fallback reply, and the human handoff in Inbox. Customers can type `agent` to request the team. An agent can also take over any thread and return it to automation when finished.

Bot progress belongs to a specific conversation and published version. Duplicate inbound events do not trigger another reply. Opt-out keywords skip automated responses. An active bot flow takes precedence over keyword replies. Human handoff pauses both until an agent returns the thread to automation. The bot sends replies inside the customer service window. [WhatsApp Business Messaging Policy](https://business.whatsapp.com/policy/)

## 4. Maintain accounts and handle failures

| Action or condition | Expected behavior |
| --- | --- |
| **Replace token** | Verify the replacement against the WABA and its enabled numbers before switching. Show missing access per affected number. |
| **Token expired or access revoked** | Mark the account **Action required**, expose the reason, and pause affected sends. Resume after verification and recheck scheduled jobs before sending. |
| **Disconnect a number** | Disable sends and routing for that number, preserve conversation history, and pause its queued campaigns and automations. Other numbers keep working. |
| **Disconnect an account** | Confirm the impact on all its numbers before disconnecting. Disable their sending and routing, and clear stored credentials when they are no longer needed. |
| **Temporary sending failure** | Retry eligible failures with backoff. Preserve the selected sender and track each send attempt. When a timeout leaves the result uncertain, reconcile available status before resending to avoid duplicates. |
| **Permanent sending failure** | Show the Meta error and the action the user can take. Keep other recipients or connected accounts moving independently. |

## Data and routing rules

- **Account connection** belongs to a workspace and stores the WABA ID, connection state, and encrypted credential reference.
- **Business number** belongs to an account connection and stores the Meta Phone Number ID, display number, label, team access, and health.
- **Conversation** is identified by workspace, business number, and customer WhatsApp identity. **Messages** belong to a conversation and retain Meta message IDs for status updates.
- **Templates** belong to the WABA. **Campaigns and outbound automations** reference the exact sender number. Workers resolve its current credentials and verify access before sending.
- Audit account and number connections, credential replacements, disconnects, routing changes, and campaign launches with the responsible actor and timestamp.

## Delivery phases

1. **MVP** — Manual multi-account and multi-number setup, webhooks, test messages, Inbox with same-number replies, basic contacts and consent, template sync and approved template sends, delivery tracking, and admin connection health.
2. **Campaigns and operations** — Template creation and approval tracking, audience filters and CSV import, scheduled campaigns, automations, analytics, and usage billing reports.
3. **Advanced** — Meta Embedded Signup, WhatsApp Flows, catalog support, ad referral attribution where available, CRM integrations, AI reply drafts, and calling for eligible accounts.

## MVP acceptance criteria

- One workspace connects **two different WABAs**, with **two numbers on one WABA**. The owner can test all three senders independently.
- A single customer messages two connected numbers. The inbox shows two separate threads and each reply leaves from the number that received the message.
- Templates from the wrong WABA cannot be selected or sent. Free-form sending outside the customer service window is blocked.
- Another workspace cannot view the accounts, numbers, contacts, conversations, or credentials. An agent cannot reply through a number outside their access.
- A duplicate webhook event produces a single message. Delivery events appear against the correct message and number.
- Disconnecting one number stops new sends from it without affecting the other connected numbers. Admin can identify the affected workspace, account, and number in the existing monitoring screens.
