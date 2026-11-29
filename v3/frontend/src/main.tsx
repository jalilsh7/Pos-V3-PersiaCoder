import { StrictMode } from "react";
import { createRoot } from "react-dom/client";
import { App } from "./app/App";
import { PublicStorefrontEntry } from "./features/storefront/PublicStorefrontEntry";
import "./styles.css";

const root = document.getElementById("root");
if (!root) throw new Error("Missing #root element");

function Root() {
  const [showAdmin, setShowAdmin] = useState(false);
  return showAdmin ? <App /> : <PublicStorefrontEntry onAdminFallback={() => setShowAdmin(true)} />;
}

import { useState } from "react";

createRoot(root).render(
  <StrictMode>
    <Root />
  </StrictMode>,
);
