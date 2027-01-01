---
title: Mac app
description: The state of all servers in the menu bar of the Mac: setting up, meaning of the symbols, notifications.
group: More
icon: device-desktop
slug: mac-app
---

**OWPanel Status** is a small app for the menu bar of the Mac. A symbol shows whether all servers are well; a click opens the overview with load, updates and open alerts. The app only reads. Restarting, updating and configuring stay in the panel, which a click on a server opens.

## Requirements

- macOS 14 or newer
- a panel that offers the right "Read the status of all servers" under **System → API**
- Xcode 16 or newer to build it, free from the App Store

## Installing

There is no finished app to download yet. You build it from the source:

```bash
git clone https://github.com/goettlichit/owpanel.git
cd owpanel/macos
xcodebuild build -project OWPanelBar.xcodeproj -scheme OWPanelBar -configuration Release -derivedDataPath build
cp -R build/Build/Products/Release/OWPanelBar.app /Applications/
open /Applications/OWPanelBar.app
```

The app only appears in the menu bar, not in the Dock.

## Connecting

1. In the panel under **System → API** create a separate token, for example "Mac", with only the right **Read the status of all servers**. Do not use the homepage's token for this.
2. Leave **Only from these addresses** empty if your connection has no fixed address.
3. In the app click the gear, enter the address of the panel and the token, **Connect**.

The token is kept in the keychain of the Mac. If the Mac gets lost, revoke it in the panel; the app then shows nothing anymore.

## Symbols

| Symbol | Meaning |
|---|---|
| Check mark | All servers answer, no alert is open |
| Orange triangle | Open alert, security updates or a restart that is needed |
| Red octagon | A server does not answer |
| Question mark | Not connected, or the panel cannot be reached |

The number next to it names the open alerts. Ordinary updates that are not about security are shown at the server but do not color the symbol.

## Settings

- **Refresh:** every minute, every 5 or every 15 minutes. After waking up the app asks at once.
- **Notify:** a notification when a server fails or is back, and when a new alert is added.
- **Open at login**

While the Mac sleeps the app reports nothing. For reliable messages set up the [notifications](docs:notifications) in the panel.

## If the app does not connect

| Message | Cause |
|---|---|
| Token not valid or expired | Create a new token in the panel |
| Right missing | Tick "Read the status of all servers" at the token |
| Address not allowed | Empty or extend the allowed addresses of the token |
| Panel does not offer the status yet | Update OWPanel |
