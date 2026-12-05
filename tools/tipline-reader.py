#!/usr/bin/env python3
"""Read downloaded AstrX tips on the recipient's computer (Tk, PHP with sodium)."""

import subprocess
import tkinter as tk
from pathlib import Path
from tkinter import filedialog, messagebox, ttk
from tkinter.scrolledtext import ScrolledText


def main():
    window = tk.Tk()
    window.title("AstrX tip reader")
    window.columnconfigure(0, weight=1)
    window.rowconfigure(2, weight=1)
    helper = Path(__file__).resolve().with_name("tipline.php")
    key_file = None
    status = tk.StringVar(value="Choose your original tipline secret key or saved keygen file.")

    def show_text(value):
        output.configure(state="normal")
        output.delete("1.0", "end")
        output.insert("1.0", value)
        output.configure(state="disabled")

    def choose_key():
        nonlocal key_file
        path = filedialog.askopenfilename(parent=window, title="Choose your tipline secret key")
        if path:
            key_file = path
            show_text("")
            status.set(f"Key file: {Path(path).name}")
            open_tip.configure(state="normal")

    def read_tip():
        path = filedialog.askopenfilename(parent=window, title="Open a downloaded tip",
                                          filetypes=[("Encrypted tips", "*.b64"), ("All files", "*")])
        if not path:
            return
        show_text("")
        try:
            result = subprocess.run(["php", str(helper), "decrypt", key_file, path],
                                    capture_output=True, encoding="utf-8", errors="replace")
        except OSError as error:
            messagebox.showerror("Could not start PHP", str(error), parent=window)
            return
        if result.returncode and not result.stdout:
            messagebox.showerror("Could not read tip", result.stderr.strip(), parent=window)
            return
        status.set(f"{Path(path).name} · {Path(key_file).name}")
        show_text(result.stdout + result.stderr)

    controls = ttk.Frame(window, padding=8)
    controls.grid(row=0, column=0, sticky="w")
    ttk.Button(controls, text="Choose key…", command=choose_key).pack(side="left")
    open_tip = ttk.Button(controls, text="Open encrypted tip…", command=read_tip, state="disabled")
    open_tip.pack(side="left", padx=8)
    ttk.Label(window, textvariable=status, padding=(8, 0)).grid(row=1, column=0, sticky="w")
    output = ScrolledText(window, width=70, height=20, wrap="word", state="disabled",
                          exportselection=False)
    output.grid(row=2, column=0, sticky="nsew", padx=8, pady=8)
    window.mainloop()


if __name__ == "__main__":
    main()
