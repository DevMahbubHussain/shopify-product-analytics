import type { AiAppGuide } from "./aiAppSetup.ts";
import { needsPublicLink } from "./aiAppSetup.ts";

export function AiAppSteps({
  guide,
  connectionLink,
  copiedKey,
  onCopy,
}: {
  guide: AiAppGuide;
  connectionLink: string;
  copiedKey: string | null;
  onCopy: (value: string, key: string) => void;
}) {
  return (
    <s-stack gap="base">
      {needsPublicLink(guide, connectionLink) && (
        <s-banner tone="warning" heading={`${guide.name} needs a public link`}>
          This app connects to your store from its own servers, so it needs a public https connection
          link. The current link only works on this computer.
        </s-banner>
      )}

      <s-ordered-list>
        {guide.steps.map((step, index) => {
          const key = `${guide.id}-${index}`;
          const copy = step.copy;
          return (
            <s-list-item key={key}>
              <s-stack gap="small">
                <s-text>{step.text}</s-text>
                {copy && (
                  <s-stack direction="inline" gap="small" alignItems="center">
                    <s-box background="subdued" padding="small" borderRadius="base">
                      <code style={{ wordBreak: "break-all" }}>{copy.value}</code>
                    </s-box>
                    <s-button icon="clipboard" onClick={() => onCopy(copy.value, key)}>
                      {copiedKey === key ? "Copied" : copy.label}
                    </s-button>
                  </s-stack>
                )}
              </s-stack>
            </s-list-item>
          );
        })}
      </s-ordered-list>

      {guide.note && <s-text color="subdued">{guide.note}</s-text>}
    </s-stack>
  );
}
